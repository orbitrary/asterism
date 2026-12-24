<?php

declare(strict_types=1);

namespace App\Tests\Identity;

use App\Access\Principal;
use App\Identity\IdentityFailure;
use App\Identity\LdapLogin;
use App\Identity\OAuthLogin;
use App\Identity\OpenId;
use App\Identity\ProviderHttp;
use App\Identity\Providers;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Exercise the real authorization-code client against local provider responses.
 *
 * @phpstan-type Transaction array{
 *     request: \Psr\Http\Message\RequestInterface, response: ?\Psr\Http\Message\ResponseInterface,
 *     error: ?\Throwable, options: array<string, mixed>
 * }
 */
final class OAuthLoginTest extends TestCase
{
    private const CALLBACK = 'https://gateway.example.org/return';
    private const CONFIG = [
        'type' => 'oauth', 'issuer' => 'https://login.example.org',
        'authorization_endpoint' => 'https://login.example.org/authorize',
        'token_endpoint' => 'https://login.example.org/token',
        'userinfo_endpoint' => 'https://accounts.example.org/me',
        'client_id' => 'gateway', 'client_secret' => 'synthetic-only',
        'subject' => 'id', 'username' => 'name', 'groups' => 'roles', 'credentials' => ['weather_key'],
    ];
    private const USER = [
        'id' => 42,
        'name' => 'user',
        'roles' => ['editor'],
        'weather_key' => 'value',
        'private' => 'omit',
    ];
    private const TOKEN = ['access_token' => 'fixture-token', 'token_type' => 'bearer', 'expires_in' => 300];

    private MockHandler $responses;
    private Providers $providers;
    /** @var list<Transaction> */
    private array $history = [];

    protected function setUp(): void
    {
        $stack = HandlerStack::create($this->responses = new MockHandler());
        $stack->push(Middleware::history($this->history));
        $http = new ProviderHttp($stack);
        $this->providers = new Providers(new OAuthLogin($http, new OpenId($http)), new LdapLogin());
    }

    /** The verifier stays on the server until the back-channel token exchange. */
    public function testOAuthAndFreshProfile(): void
    {
        $this->responses->append(
            self::json(self::TOKEN),
            self::json(self::USER),
            self::json(['id' => 42, 'name' => 'new']),
        );
        $begin = $this->providers->begin(self::CONFIG, self::CALLBACK, 'state-from-session');
        parse_str(parse_url($begin['url'], PHP_URL_QUERY), $query);
        self::assertSame('state-from-session', $query['state']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertStringNotContainsString('synthetic-only', $begin['url']);
        $user = $this->providers->finish(self::CONFIG, self::CALLBACK, 'code', $begin['context']);
        self::assertSame('42', $user->id);
        self::assertSame('oauth:https://login.example.org', $user->issuer);
        self::assertSame(['editor'], $user->groups);
        self::assertSame(['weather_key' => 'value'], $user->claims);
        self::assertSame('fixture-token', $user->subjectToken);
        $request = $this->history[0]['request'];
        parse_str((string) $request->getBody(), $params);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('code', $params['code']);
        self::assertSame(self::CALLBACK, $params['redirect_uri']);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $params['code_verifier'], true)), '+/', '-_'), '=');
        self::assertSame($challenge, $query['code_challenge']);
        self::assertStringNotContainsString($params['code_verifier'], $begin['url']);
        $updated = $this->providers->renew(self::CONFIG, $user);
        self::assertSame('new', $updated->username);
        self::assertSame([], $updated->groups);
        self::assertSame([], $updated->claims);
        self::assertSame('Bearer fixture-token', $this->history[2]['request']->getHeaderLine('Authorization'));
    }

    /** HTTP failures and invalid external profiles never escape as vendor errors. */
    #[DataProvider('invalidResponses')]
    public function testRejectedResponses(Response $response): void
    {
        $this->responses->append(self::json(self::TOKEN), $response);
        $begin = $this->providers->begin(self::CONFIG, self::CALLBACK, 'state');
        try {
            $this->providers->finish(self::CONFIG, self::CALLBACK, 'code', $begin['context']);
            self::fail('Expected failure.');
        } catch (IdentityFailure $failure) {
            self::assertSame('authentication_failed', $failure->getMessage());
            self::assertNull($failure->getPrevious());
            self::assertCount(2, $this->history);
        }
    }

    /** @return iterable<string, array{Response}> */
    public static function invalidResponses(): iterable
    {
        yield 'redirect' => [new Response(302, ['Location' => 'https://other.example.org'], json_encode(self::USER))];
        yield 'invalid status' => [new Response(403, [], json_encode(self::USER))];
        yield 'oversize' => [self::json(self::USER + ['extra' => str_repeat('x', 1_048_577)])];
        yield 'missing id' => [self::json(['name' => 'user'])];
        yield 'invalid groups' => [self::json(['roles' => [false]] + self::USER)];
        yield 'credential object' => [self::json(['weather_key' => ['a']] + self::USER)];
    }

    /** Require login on expiry, an issuer change, or a new subject. */
    public function testRenewalIsBoundToOriginalIdentity(): void
    {
        $this->responses->append(self::json(self::USER));
        $issuer = 'oauth:' . self::CONFIG['issuer'];
        foreach ([['local', time() + 60], [$issuer, time() - 1], [$issuer, time() + 60]] as [$provider, $end]) {
            $user = new Principal('another', '', [], $provider, [], 'fixture-token', $end);
            try {
                $this->providers->renew(self::CONFIG, $user);
                self::fail('Expected failure.');
            } catch (IdentityFailure $failure) {
                self::assertSame('login_required', $failure->getMessage());
            }
        }
        self::assertCount(1, $this->history);
    }

    /** A configuration change cannot send a pending code to another provider. */
    public function testEndpointChangeBeforeExchange(): void
    {
        $begin = $this->providers->begin(self::CONFIG, self::CALLBACK, 'state');
        $config = ['token_endpoint' => 'https://other.example.org/token'] + self::CONFIG;
        $this->expectException(IdentityFailure::class);
        try {
            $this->providers->finish($config, self::CALLBACK, 'code', $begin['context']);
        } finally {
            self::assertSame([], $this->history);
        }
    }

    /**
     * Generate a synthetic provider response.
     *
     * @param array<string, string|int|list<bool|string>> $data
     */
    private static function json(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }
}
