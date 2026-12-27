<?php

declare(strict_types=1);

namespace App\Tests\Credentials;

use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Configuration\SecuritySettings;
use App\Credentials\CredentialPlan;
use App\Credentials\ExchangeGrant;
use App\Credentials\PersonalTokens;
use App\Credentials\Resolver;
use App\Credentials\TokenExchange;
use App\Discovery\RemoteTools;
use App\Gateway\ToolFailure;
use App\Identity\ProviderHttp;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise the real grant serializer and provider ordering against a fixed in-memory endpoint. */
final class ResolverTest extends TestCase
{
    private string $directory;
    private Resolver $resolver;
    private MockHandler $http;
    private SecuritySettings $settings;
    private Principal $caller;
    private Connection $service;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $vault = new Vault($this->directory, base64_encode(random_bytes(32)));
        $personal = new PersonalTokens($vault, new MockClock());
        $this->http = new MockHandler();
        $provider = new ProviderHttp(HandlerStack::create($this->http));
        $this->resolver = new Resolver($personal, new TokenExchange($provider));
        $this->settings = new SecuritySettings('https://gateway.example.org', ['type' => 'oidc'], [
            'endpoint' => 'https://id.example.org/token',
            'client_id' => 'asterism',
            'client_secret' => 'fixture-secret',
        ]);
        $this->caller = new Principal('123', 'alex', [], 'https://id.example.org', [], 'provider-subject');
        $this->service = $this->target(new CredentialPlan('bearer', [
            (object) ['type' => 'claim', 'claim' => 'weather_key'],
            (object) ['type' => 'exchange', 'audience' => 'weather'],
            (object) ['type' => 'personal'], (object) ['type' => 'service'],
        ]));
        $code = $personal->start($this->caller, $this->service);
        $personal->save($this->caller, $this->service, $code, 'personal-token');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** Give each plan the same static account so accidental privilege fallback is observable. */
    private function target(CredentialPlan $plan): Connection
    {
        return new Connection(
            'weather',
            'Weather',
            'wt',
            'https://weather.example.org',
            new Policy(),
            [],
            'service-token',
            auth: $plan
        );
    }

    /** A dedicated credential wins. A local caller without one skips exchange and has no access to Alex's data. */
    public function testOrder(): void
    {
        $caller = new Principal(
            '123',
            'alex',
            [],
            'https://id.example.org',
            ['weather_key' => 'dedicated'],
            'provider-subject'
        );
        self::assertSame(
            ['Authorization' => 'Bearer dedicated'],
            $this->resolver->resolve($this->service, $caller, $this->settings)->headers()
        );
        $local = new Principal('123', 'alex', []);
        self::assertSame(
            'service-token',
            $this->resolver->resolve($this->service, $local, $this->settings)->credential
        );
        self::assertNull($this->http->getLastRequest());
    }

    /** An unusable token must fail before contacting the next provider. */
    public function testNoSubjectForwarding(): void
    {
        $caller = new Principal('123', 'alex', [], 'https://id.example.org', ['weather_key' => 'original'], 'original');
        $this->expectExceptionMessage('invalid_upstream_credential');
        $this->resolver->resolve($this->service, $caller, $this->settings);
    }

    /** Inspect the exact grant sent over HTTPS and the token that reaches the service. */
    public function testExchange(): void
    {
        $this->respond(200, [
            'access_token' => 'weather-only',
            'issued_token_type' => ExchangeGrant::ACCESS,
            'token_type' => 'Bearer'
        ]);
        $target = $this->resolver->resolve($this->service, $this->caller, $this->settings);
        self::assertSame(['Authorization' => 'Bearer weather-only'], $target->headers());
        $request = $this->http->getLastRequest();
        self::assertSame('https://id.example.org/token', (string) $request->getUri());
        self::assertSame('POST', $request->getMethod());
        parse_str((string) $request->getBody(), $fields);
        self::assertSame('urn:ietf:params:oauth:grant-type:token-exchange', $fields['grant_type']);
        self::assertSame('provider-subject', $fields['subject_token']);
        self::assertSame(ExchangeGrant::ACCESS, $fields['subject_token_type']);
        self::assertSame(ExchangeGrant::ACCESS, $fields['requested_token_type']);
        self::assertSame('weather', $fields['audience']);
        self::assertSame('fixture-secret', $fields['client_secret']);
    }

    /** The authorization server explicitly lacks grant support. A personal credential takes precedence. */
    public function testUnsupported(): void
    {
        $this->respond(400, ['error' => 'unsupported_grant_type']);
        self::assertSame(
            'personal-token',
            $this->resolver->resolve($this->service, $this->caller, $this->settings)->credential
        );
    }

    /**
     * Fail closed on denials, temporary failures, redirects, malformed responses and token reflection.
     *
     * @return iterable<array{int, array<string, string>}>
     */
    public static function refusals(): iterable
    {
        yield [400, ['error' => 'invalid_target']];
        yield [403, ['error' => 'unsupported_grant_type']];
        yield [401, ['error' => 'invalid_client']];
        yield [500, ['error' => 'unsupported_grant_type']];
        yield [302, []];
        yield [200, ['error' => 'unsupported_grant_type']];
        yield [200, ['access_token' => 'missing-type']];
        yield [200, [
            'access_token' => 'provider-subject',
            'token_type' => 'bearer',
            'issued_token_type' => ExchangeGrant::ACCESS
        ]];
    }

    /**
     * No second request can follow a refusal, even with working personal and shared alternatives.
     *
     * @param array<string, string> $response
     */
    #[DataProvider('refusals')]
    public function testRefusal(int $status, array $response): void
    {
        $this->respond($status, $response);
        $this->expectExceptionMessage('exchange_failed');
        $this->resolver->resolve($this->service, $this->caller, $this->settings);
    }

    /** A storage failure must interrupt a workflow with a safe tool error, never a service account. */
    public function testVaultUnavailable(): void
    {
        $vault = new Vault($this->directory, base64_encode(random_bytes(32)));
        $personal = new PersonalTokens($vault, new MockClock());
        $http = new ProviderHttp(HandlerStack::create($this->http));
        $resolver = new Resolver($personal, new TokenExchange($http));
        $this->respond(400, ['error' => 'unsupported_grant_type']);
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('credentials_unavailable');
        $resolver->resolve($this->service, $this->caller, $this->settings);
    }

    /**
     * Return a single OAuth response without contacting a remote endpoint.
     *
     * @param array<string, string> $fields
     */
    private function respond(int $status, array $fields): void
    {
        $this->http->append(new Response($status, ['Content-Type' => 'application/json'], json_encode($fields)));
    }

    /** HTTP credentials use exactly one operator-selected header. */
    public function testHeaders(): void
    {
        self::assertSame(['Authorization' => 'Token secret'], (new CredentialPlan('token', []))->headers('secret'));
        self::assertSame(
            ['X-Weather' => 'custom-value'],
            (new CredentialPlan('custom', [], 'X-Weather'))->headers('custom-value')
        );
        $basic = $this->target(new CredentialPlan('basic', []))->resolved('alex%40example.org:p%40ss%3Aword');
        self::assertSame(
            ['Authorization' => 'Basic ' . base64_encode('alex@example.org:p@ss:word')],
            $basic->headers()
        );
        $this->expectExceptionMessage('unsafe_response');
        $basic->response(['message' => 'Echoed p@ss:word']);
    }

    /** JSON quoting must not hide a credential in an upstream result. */
    public function testEscapedResponse(): void
    {
        $service = $this->target(new CredentialPlan('custom', [], 'X-Weather'))->resolved('test"credential');
        $this->expectExceptionMessage('unsafe_response');
        $service->response(['error' => 'Value test"credential rejected']);
    }

    /** Reject a leaked credential before caching an upstream contract. */
    public function testEscapedDiscovery(): void
    {
        $this->expectExceptionMessage('invalid_upstream_catalog');
        (new RemoteTools())->record('weather', ['error' => 'Value test"credential rejected'], ['test"credential']);
    }
}
