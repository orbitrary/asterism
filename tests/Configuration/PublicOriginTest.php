<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\SecuritySettings;
use App\Configuration\YamlFiles;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

/** Resolve one fixed origin for the deployment, independently of incoming HTTP headers. */
final class PublicOriginTest extends WebTestCase
{
    private const LOCAL_URI = 'http://127.0.0.1:8000';

    /** The default installation can take its public origin from Symfony alone. */
    #[WithEnvironmentVariable('DEFAULT_URI', 'https://gateway.example.org:8443')]
    #[WithEnvironmentVariable('ASTERISM_CONFIG', 'mcp.yaml')]
    #[WithEnvironmentVariable('TEST_ALEX_HASH', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa')]
    public function testEnvironmentBinding(): void
    {
        self::getContainer()->set(YamlFiles::class, new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter()));
        $config = self::getContainer()->get(ConfigLoader::class)->load();
        self::assertSame('https://gateway.example.org:8443', $config->security->origin);
    }

    /** Only the automatic HTTP address is ignored. Local HTTPS still supplies a public origin. */
    #[WithEnvironmentVariable('TEST_ALEX_HASH', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa')]
    #[TestWith([self::LOCAL_URI, null])]
    #[TestWith(['https://127.0.0.1:8001', 'https://127.0.0.1:8001'])]
    public function testLocalServerOrigin(string $uri, ?string $expected): void
    {
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        $loader = new ConfigLoader($files, 'mcp.yaml', null, $uri, 'dev', $uri . '/');
        self::assertSame($expected, $loader->load()->security->origin);
    }

    /** The local HTTP server must never serve OAuth or credential forms for the YAML HTTPS origin. */
    #[WithEnvironmentVariable('ASTERISM_IDP_SECRET', 'synthetic-only')]
    public function testLocalServerKeepsHttpsOrigin(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $root = TemporaryDirectory::path('asterism-origin-');
        $filesystem = new Filesystem();
        $files = new YamlFiles($root, new ArrayAdapter());
        $vault = new Vault($root . '/vault', base64_encode(random_bytes(32)));
        $loader = new ConfigLoader($files, 'oidc.yaml', $vault, self::LOCAL_URI, 'dev', self::LOCAL_URI . '/');
        self::getContainer()->set(Vault::class, $vault);
        self::getContainer()->set(ConfigLoader::class, $loader);

        try {
            $filesystem->copy(__DIR__ . '/../../docs/examples/oidc.yaml', $root . '/oidc.yaml');
            $filesystem->copy(__DIR__ . '/../../docs/examples/weather.yaml', $root . '/asterism/weather.yaml');
            foreach (['/.well-known/oauth-authorization-server', '/credentials'] as $path) {
                $client->request('GET', 'https://gateway.example.org' . $path);
                self::assertResponseIsSuccessful();
                $client->request('GET', self::LOCAL_URI . $path);
                self::assertResponseStatusCodeSame(404);
                $client->request('GET', 'http://gateway.example.org' . $path);
                self::assertResponseStatusCodeSame(404);
            }
        } finally {
            $filesystem->remove($root);
        }
    }

    /** Keep rejecting mismatched or malformed overrides and all production HTTP origins. */
    #[TestWith(['prod', self::LOCAL_URI, self::LOCAL_URI . '/'])]
    #[TestWith(['dev', self::LOCAL_URI, null])]
    #[TestWith(['dev', self::LOCAL_URI, 'http://127.0.0.1:8001/'])]
    #[TestWith(['dev', 'http://gateway.example.org', 'http://gateway.example.org/'])]
    #[TestWith(['dev', self::LOCAL_URI . '/path', self::LOCAL_URI . '/path/'])]
    #[TestWith(['dev', 'http://127.0.0.1:0', 'http://127.0.0.1:0/'])]
    #[TestWith(['dev', 'http://127.0.0.1:65536', 'http://127.0.0.1:65536/'])]
    public function testInvalidServerOverride(string $environment, string $uri, ?string $route): void
    {
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        $loader = new ConfigLoader($files, 'mcp.yaml', null, $uri, $environment, $route);
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('Invalid security endpoint');
        $loader->load();
    }

    /** The environment overrides YAML only when it supplies an explicit value. */
    #[TestWith([null, 'https://yaml.example.org'])]
    #[TestWith(['', 'https://yaml.example.org'])]
    #[TestWith(['https://env.example.org', 'https://env.example.org'])]
    #[TestWith(['https://ENV.example.org:443', 'https://env.example.org'])]
    public function testPrecedence(?string $env, string $expected): void
    {
        $settings = (object) ['public_url' => 'https://yaml.example.org'];
        $security = SecuritySettings::fromConfig($settings, null, $env);
        self::assertSame($expected, $security->origin);
        self::assertSame($expected . '/mcp', $security->resource());
    }

    /** A malformed override must never silently select the YAML address. */
    #[TestWith(['http://localhost'])]
    #[TestWith(['https://wrong.example.org/'])]
    #[TestWith(['https://wrong.example.org/subpath'])]
    #[TestWith(['https://user@wrong.example.org'])]
    #[TestWith(['https://wrong.example.org?query'])]
    #[TestWith(['https://wrong.example.org#fragment'])]
    #[TestWith(['https://wrong.example.org:0'])]
    #[TestWith(['https://wrong.example.org:65536'])]
    #[TestWith([' '])]
    public function testInvalidOverride(string $env): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('DEFAULT_URI');
        SecuritySettings::fromConfig((object) ['public_url' => 'https://yaml.example.org'], null, $env);
    }
}
