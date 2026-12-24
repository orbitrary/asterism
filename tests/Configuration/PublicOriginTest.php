<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\SecuritySettings;
use App\Configuration\YamlFiles;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** Resolve one fixed origin for the deployment, independently of incoming HTTP headers. */
final class PublicOriginTest extends KernelTestCase
{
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
