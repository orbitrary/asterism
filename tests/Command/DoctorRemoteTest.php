<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\DoctorCommand;
use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Identity\LdapLogin;
use App\Identity\ProviderHttp;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use App\Tests\Fixtures\Upstreams;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Ldap\LdapInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Exercise the registered checks with a temporary deployment and intercepted network transports.
 *
 * @phpstan-type Service array{
 *     type?: string, state?: string, specs?: string, server?: string, policy?: string,
 *     tools?: list<array<string, string>>
 * }
 */
final class DoctorRemoteTest extends KernelTestCase
{
    private const SERVICE = ['--connectivity' => 'git', '--catalog' => 'git', '--user' => 'alex'];
    private const ISSUER = 'https://login.example.org';
    private const PROVIDER = [
        'issuer' => self::ISSUER,
        'client_id' => 'private',
        'client_secret' => '%env(TEST_PROBE_TOKEN)%'
    ];
    private string $directory;
    private MockHttpClient $http;
    private MockHandler $provider;
    private ArrayAdapter $cache;

    /** Keep every credential, vault record and cache entry local to one test. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', random_bytes(20));
        $_SERVER['TEST_PROBE_TOKEN'] = 'synthetic-private-token';
        $vault = new Vault($this->directory . '/vault', base64_encode(random_bytes(32)));
        $files = new YamlFiles($this->directory, new ArrayAdapter());
        $container = self::getContainer();
        $container->set(Vault::class, $vault);
        $container->set(ConfigLoader::class, new ConfigLoader($files, 'gateway.yaml', $vault));
        $container->set('cache.app', $this->cache = new ArrayAdapter());
        $this->http = new MockHttpClient([]);
        $container->set(
            ProviderHttp::class,
            new ProviderHttp(HandlerStack::create($this->provider = new MockHandler()))
        );
    }

    /** Discard this deployment and its synthetic secrets. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH'], $_SERVER['TEST_PROBE_TOKEN']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Remote checks require explicit options and a local user for every service. */
    public function testOfflineByDefault(): void
    {
        $tester = $this->command(provider: ['type' => 'oidc'] + self::PROVIDER);
        self::assertSame(Command::SUCCESS, $tester->run([])->statusCode);
        foreach ([['--connectivity' => 'git'], ['--catalog' => 'git'], ['--user' => 'alex']] as $invalid) {
            self::assertSame(Command::INVALID, $tester->run($invalid)->statusCode);
        }
        self::assertNull($this->provider->getLastRequest());
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /**
     * An untrusted ID, a hidden service or a failed local check cannot initiate a request.
     *
     * @param Service $service
     * @param array<string, string> $overrides
     */
    #[TestWith([['policy' => 'deny']])]
    #[TestWith([['policy' => 'hidden']])]
    #[TestWith([['tools' => [['match' => '*', 'policy' => 'deny']]]])]
    #[TestWith([['server' => 'http://invalid.example.org']])]
    #[TestWith([[], ['--user' => 'unknown']])]
    #[TestWith([[], ['--connectivity' => 'https://private.example.org', '--catalog' => 'absent']])]
    public function testRejectedTargets(array $service, array $overrides = []): void
    {
        $result = $this->command($service)->run($overrides + self::SERVICE);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertStringNotContainsString('example.org', $result->getOutput());
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** HEAD is anonymous. A dry-run catalog check uses the configured credential and leaves no snapshot. */
    public function testAuthenticatedCatalog(): void
    {
        $head = new MockResponse('', ['http_code' => 405]);
        $spec = new MockResponse(file_get_contents(__DIR__ . '/../../docs/examples/issues.yaml'));
        $this->http->setResponseFactory([$head, $spec]);
        $result = $this->command(['type' => 'openapi', 'state' => 'hold'])->run(self::SERVICE);
        self::assertSame(Command::SUCCESS, $result->statusCode, $result->getOutput());
        self::assertSame('HEAD', $head->getRequestMethod());
        self::assertSame('https://git.example.org/mcp', $head->getRequestUrl());
        self::assertSame(0, $head->getRequestOptions()['max_redirects']);
        self::assertGreaterThan(0, $head->getRequestOptions()['max_duration']);
        self::assertArrayNotHasKey('authorization', $head->getRequestOptions()['normalized_headers']);
        self::assertSame('GET', $spec->getRequestMethod());
        self::assertGreaterThan(0, $spec->getRequestOptions()['max_duration']);
        self::assertLessThanOrEqual(2, $spec->getRequestOptions()['max_duration']);
        self::assertContains('Authorization: Bearer synthetic-private-token', $spec->getRequestOptions()['headers']);
        self::assertSame([], array_filter($this->cache->getValues()));
        foreach (['private', 'alex', 'git', 'example.org', 'list_issues'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $result->getOutput());
        }
    }

    /** A passing catalog check needs at least one selected and visible operation across all pages. */
    #[TestWith([false, 'create_issue', Command::SUCCESS])]
    #[TestWith([false, 'unknown', Command::FAILURE])]
    #[TestWith([true, 'list_issues', Command::FAILURE])]
    public function testMcp(bool $fail, string $selector, int $status): void
    {
        $upstream = new Upstreams(new MockClock());
        $upstream->failSecondPage = $fail;
        $this->http = $upstream->client();
        $result = $this->command(['tools' => [['name' => $selector]]])->run(['--catalog' => 'git', '--user' => 'alex']);
        self::assertSame($status, $result->statusCode, $result->getOutput());
        self::assertSame(4, $upstream->requests);
        self::assertSame([], array_filter($this->cache->getValues()));
    }

    /** A local specification needs no credential exchange or live API request. */
    public function testLocalCatalog(): void
    {
        (new Filesystem())->copy(__DIR__ . '/../../docs/examples/issues.yaml', $this->directory . '/api.yaml');
        $command = $this->command(['type' => 'openapi', 'specs' => 'api.yaml']);
        self::assertSame(Command::SUCCESS, $command->run(['--catalog' => 'git', '--user' => 'alex'])->statusCode);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** Show independent failures without exposing provider URLs, response text or credentials. */
    public function testIndependentFailures(): void
    {
        $this->http->setResponseFactory([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('private', ['http_code' => 403])
        ]);
        $result = $this->command(['type' => 'openapi'])->run(self::SERVICE + ['--provider' => true]);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertSame(3, substr_count($result->getOutput(), '[FAIL]'));
        self::assertStringNotContainsString('private', $result->getOutput());
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /** Each requested probe reports its own outcome without identifying users or endpoints. */
    public function testJsonRemoteChecks(): void
    {
        $this->http->setResponseFactory([
            new MockResponse('', ['http_code' => 405]),
            new MockResponse('private response', ['http_code' => 403]),
        ]);
        $result = $this->command(['type' => 'openapi'])->run(self::SERVICE + ['--format' => 'json']);
        self::assertSame(Command::FAILURE, $result->statusCode);
        $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('fail', $report['status']);
        self::assertSame(['status' => 'ok'], $report['checks']['connectivity']);
        self::assertSame('fail', $report['checks']['catalog']['status']);
        self::assertStringContainsString('asterism:discover', $report['checks']['catalog']['hint']);
        self::assertArrayNotHasKey('provider', $report['checks']);
        self::assertSame(2, $this->http->getRequestsCount());
        foreach (['private', 'alex', 'git', 'example.org'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $result->getOutput());
        }
    }

    /** A metadata error terminates OIDC diagnostics before a key fetch. */
    public function testUntrustedMetadata(): void
    {
        $this->provider->append(new Response(200, [], '{"issuer":"private"}'));
        $result = $this->command(provider: ['type' => 'oidc'] + self::PROVIDER)->run(['--provider' => true]);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertStringNotContainsString('private', $result->getOutput());
        $request = $this->provider->getLastRequest();
        self::assertSame(self::ISSUER . '/.well-known/openid-configuration', (string) $request->getUri());
        self::assertFalse($request->hasHeader('Authorization'));
    }

    /** A redirect never receives a follow-up. Protected endpoints accept an anonymous HEAD probe. */
    public function testOAuthReachability(): void
    {
        $this->http->setResponseFactory([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://other.example.org/']]),
            new MockResponse('', ['http_code' => 405]),
            new MockResponse('', ['http_code' => 401]),
        ]);
        $provider = ['type' => 'oauth', 'authorization_endpoint' => self::ISSUER . '/authorize',
            'token_endpoint' => self::ISSUER . '/token', 'userinfo_endpoint' => self::ISSUER . '/me'] + self::PROVIDER;
        $result = $this->command(provider: $provider)->run(['--provider' => true]);
        self::assertSame(Command::SUCCESS, $result->statusCode, $result->getOutput());
        self::assertSame(3, $this->http->getRequestsCount());
    }

    /** LDAPS diagnostics bind the read-only account once and never query user entries. */
    public function testLdapBind(): void
    {
        $ldap = $this->createMock(LdapInterface::class);
        $ldap->expects(self::once())->method('bind')->with('uid=reader', 'synthetic-private-token');
        $ldap->expects(self::never())->method('query');
        self::getContainer()->set(LdapLogin::class, new LdapLogin(static fn () => $ldap));
        $provider = ['type' => 'ldap', 'issuer' => 'office', 'host' => 'ldap.example.org',
            'base_dn' => 'ou=people', 'bind_dn' => 'uid=reader', 'bind_password' => '%env(TEST_PROBE_TOKEN)%'];
        $result = $this->command(provider: $provider)->run(['--provider' => true]);
        self::assertSame(Command::SUCCESS, $result->statusCode, $result->getOutput());
        self::assertStringNotContainsString('reader', $result->getOutput());
    }

    /**
     * Derive every case from a known principal and a credential-bearing service.
     *
     * @param Service $service
     * @param array<string, string>|null $provider
     */
    private function command(array $service = [], ?array $provider = null): CommandTester
    {
        $profile = Yaml::parseFile(__DIR__ . '/../Fixtures/mcp.yaml');
        $profile['settings']['discovery_timeout'] = 2;
        $service['auth'] = ['type' => 'bearer', 'credentials' => '%env(TEST_PROBE_TOKEN)%'];
        $profile['connections'][0] = $service + $profile['connections'][0];
        if ($provider) {
            $profile['settings']['public_url'] = 'https://asterism.example.org';
            $profile['settings']['oauth']['provider'] = $provider;
        }
        (new Filesystem())->dumpFile($this->directory . '/gateway.yaml', Yaml::dump($profile, 8, 2));

        self::getContainer()->set('asterism.upstream_client', $this->http);

        return new CommandTester(self::getContainer()->get(DoctorCommand::class));
    }
}
