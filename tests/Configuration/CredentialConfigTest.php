<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\InvalidConfiguration;
use App\Configuration\YamlFiles;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Reject unsafe credential combinations while loading YAML, before contacting any provider.
 *
 * @phpstan-type Settings array{public_url?: string, oauth?: array<string, mixed>}
 * @phpstan-type Auth array{
 *     type?: string, header?: string, credentials?: string, providers?: list<array<string, string>>
 * }
 */
final class CredentialConfigTest extends TestCase
{
    private const SECRET = '%env(TEST_ASTERISM_PROVIDER_SECRET)%';
    private const OAUTH = [
        'provider' => [
            'type' => 'oidc', 'issuer' => 'https://identity.example.org',
            'client_id' => 'gateway', 'client_secret' => self::SECRET, 'credentials' => ['weather_key'],
        ],
        'exchange' => [
            'endpoint' => 'https://identity.example.org/token',
            'client_id' => 'exchange', 'client_secret' => self::SECRET,
        ],
    ];
    private const SETTINGS = ['public_url' => 'https://gateway.example.org', 'oauth' => self::OAUTH];
    private const CLAIM = ['type' => 'claim', 'claim' => 'weather_key'];
    private const EXCHANGE = ['type' => 'exchange', 'audience' => 'weather'];
    private const PERSONAL = ['type' => 'personal'];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path('asterism-credentials-');
        (new Filesystem())->mkdir($this->directory);
        $_ENV['TEST_ASTERISM_PROVIDER_SECRET'] = 'synthetic-only';
    }

    protected function tearDown(): void
    {
        unset($_ENV['TEST_ASTERISM_PROVIDER_SECRET']);
        (new Filesystem())->remove($this->directory);
    }

    /** A whole number with a decimal point is a valid integer in JSON Schema. */
    public function testClaimLifetime(): void
    {
        $settings = self::SETTINGS;
        $settings['oauth']['claims_ttl'] = 35.0;
        $config = $this->load($settings, ['type' => 'bearer', 'providers' => [self::CLAIM]]);
        self::assertSame(35, $config->security->ttl);
    }

    /**
     * Exercise both the structural schema and the cross-field validation in the loader.
     *
     * @param Settings $settings
     */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettings(array $settings, string $reason, bool $vault = true): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage($reason);
        $this->load($settings, ['type' => 'bearer', 'providers' => [self::EXCHANGE]], vault: $vault);
    }

    /** @return iterable<string, array{Settings, string, 2?: bool}> */
    public static function invalidSettings(): iterable
    {
        foreach (
            [
                'http://gateway.example.org',
                'https://gateway.example.org/path',
                'https://user@gateway.example.org'
            ] as $url
        ) {
            yield $url => [['public_url' => $url] + self::SETTINGS, 'gateway.yaml'];
        }
        yield 'invalid port' => [
            ['public_url' => 'https://gateway.example.org:70000'] + self::SETTINGS,
            'Invalid security endpoint'
        ];
        yield 'no public origin' => [['oauth' => self::OAUTH], 'settings.public_url'];
        yield 'no vault key' => [self::SETTINGS, 'configured vault', false];

        $settings = self::SETTINGS;
        $settings['oauth']['provider']['username'] = 'weather_key';
        yield 'credential as display name' => [$settings, 'Credential fields'];
        $settings = self::SETTINGS;
        $settings['oauth']['provider']['credentials'] = ['sub'];
        yield 'subject as credential' => [$settings, 'Credential fields'];
        $settings = self::SETTINGS;
        unset($settings['oauth']['exchange']);
        yield 'exchange not configured' => [$settings, 'Invalid credential providers'];
        $settings['oauth']['exchange'] = ['endpoint' => 'https://identity.example.org/token'];
        yield 'incomplete exchange client' => [$settings, 'gateway.yaml'];
        $settings = self::SETTINGS;
        $settings['oauth']['exchange']['endpoint'] = 'http://identity.example.org/token';
        yield 'insecure exchange endpoint' => [$settings, 'gateway.yaml'];
        $settings['oauth']['exchange']['endpoint'] = 'https://identity.example.org:70000/token';
        yield 'invalid exchange port' => [$settings, 'Invalid security endpoint'];
        $settings = self::SETTINGS;
        $settings['oauth']['exchange']['client_secret'] = '%env(HTTP_TEST_SECRET)%';
        yield 'incoming header as exchange secret' => [$settings, 'HTTP request headers'];
        $settings = self::SETTINGS;
        $settings['oauth']['provider'] = [
            'type' => 'ldap', 'issuer' => 'office', 'host' => 'directory.example.org',
            'base_dn' => 'dc=example,dc=org', 'bind_dn' => 'uid=reader,dc=example,dc=org',
            'bind_password' => self::SECRET,
        ];
        yield 'LDAP has no subject token' => [$settings, 'Invalid credential providers'];
    }

    /**
     * A provider chain must explicitly configure its execution providers.
     *
     * @param Auth $auth
     */
    #[DataProvider('invalidAuthentication')]
    public function testInvalidAuthentication(array $auth, string $reason): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage($reason);
        $this->load(self::SETTINGS, $auth + ['type' => 'bearer']);
    }

    /** @return iterable<string, array{Auth, string}> */
    public static function invalidAuthentication(): iterable
    {
        $invalid = 'Invalid credential providers';
        yield 'claim outside allowlist' => [
            ['providers' => [['type' => 'claim', 'claim' => 'unapproved']]], 'Credential claim is not allowlisted',
        ];
        yield 'service without credentials' => [['providers' => [['type' => 'service']]], $invalid];
        yield 'no credential source' => [[], 'gateway.yaml'];
        yield 'empty provider list' => [['providers' => []], 'gateway.yaml'];
        yield 'duplicate provider' => [['providers' => [self::PERSONAL, self::PERSONAL]], $invalid];
        yield 'missing exchange audience' => [['providers' => [['type' => 'exchange']]], 'gateway.yaml'];
        foreach (['Host', 'Authorization', 'x-FoRwArDeD-host', 'X-Real-IP', 'X-HTTP-Method-Override'] as $header) {
            yield $header => [
                ['type' => 'custom', 'header' => $header, 'providers' => [self::CLAIM]],
                'Invalid custom credential header',
            ];
        }
    }

    /** Adding a discovery credential does not add an execution provider. */
    public function testIndependentDiscoveryCredential(): void
    {
        foreach ([self::CLAIM, self::EXCHANGE, self::PERSONAL] as $source) {
            $config = $this->load(self::SETTINGS, [
                'type' => 'bearer', 'providers' => [$source], 'credentials' => self::SECRET,
            ], shared: true);
            $service = $config->connections['weather'];
            self::assertSame(['Authorization' => 'Bearer synthetic-only'], $service->headers());
            self::assertSame([$source['type']], array_column($service->auth->providers, 'type'));
        }
    }

    /** A local bearer account also needs a vault for personal upstream credentials. */
    public function testPersonalCredentialsWithoutVault(): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('Invalid credential providers');
        $this->load(
            ['public_url' => self::SETTINGS['public_url']],
            ['type' => 'bearer', 'providers' => [self::PERSONAL]],
            vault: false
        );
    }

    /**
     * Load each synthetic document in an isolated cache with no key material from the deployment.
     *
     * @param Settings $settings
     * @param Auth $auth
     */
    private function load(array $settings, array $auth, bool $shared = false, bool $vault = true): GatewayConfig
    {
        $connection = [
            'id' => 'weather', 'name' => 'Weather', 'prefix' => 'wt', 'type' => 'mcp',
            'server' => 'https://weather.example.org', 'auth' => $auth,
            'discovery' => ['scope' => $shared ? 'shared' : 'personal'],
        ];
        $yaml = Yaml::dump(['settings' => $settings, 'connections' => [$connection]], 8);
        file_put_contents($this->directory . '/gateway.yaml', $yaml);
        $files = new YamlFiles($this->directory, new ArrayAdapter());
        $storage = new Vault($this->directory . '/vault', $vault ? base64_encode(random_bytes(32)) : null);

        return (new ConfigLoader($files, 'gateway.yaml', $storage))->load();
    }
}
