<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\UpdateSettings;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Exercise the update feed settings without network access or deployment secrets.
 *
 * @phpstan-type Options array<string, scalar|array{}>
 */
final class UpdateConfigTest extends TestCase
{
    private string $directory;
    private ConfigLoader $loader;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        (new Filesystem())->mkdir($this->directory);
        $this->loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'gateway.yaml');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** A deployment can switch feeds without overriding an explicit choice in a profile. */
    public function testEnvironmentDefaultAndProfilePrecedence(): void
    {
        $url = 'https://updates.example.org/versions.json';
        $this->loader = new ConfigLoader(
            new YamlFiles($this->directory, new ArrayAdapter()),
            'gateway.yaml',
            updateUrl: $url,
        );

        self::assertSame($url, $this->load()->source);
        self::assertSame($url, $this->load(['interval' => 60])->source);
        $custom = 'https://profile.example.org/releases';
        self::assertSame($custom, $this->load(['source' => $custom])->source);
        $this->expectException(InvalidConfiguration::class);
        UpdateSettings::fromConfig(null, 'http://example.test/versions.json');
    }

    /** Existing gateway files get an eight-hour interval. A local change takes effect on the next load. */
    public function testDefaultsAndReload(): void
    {
        $defaults = $this->load();
        self::assertTrue($defaults->enabled);
        self::assertSame(480, $defaults->interval);
        self::assertSame('https://docs.aavion.dev/versions.json', $defaults->source);
        self::assertFalse($this->load(['enabled' => false])->enabled);

        $source = 'https://releases.example.org:8443/versions.json?name=Public%20Feed&schema=1';
        $custom = $this->load(['source' => $source, 'interval' => 1]);
        self::assertTrue($custom->enabled);
        self::assertSame(1, $custom->interval);
        self::assertSame($source, $custom->source);
        self::assertSame(43_200, $this->load(['interval' => 43_200.0])->interval);
        self::assertEquals($defaults, $this->load());
    }

    /**
     * Invalid feed settings cannot become a request snapshot.
     *
     * @param Options $options
     */
    #[DataProvider('invalidOptions')]
    public function testInvalidSettings(array $options): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->load($options);
    }

    /** @return iterable<string, array{Options}> */
    public static function invalidOptions(): iterable
    {
        yield 'unknown key' => [['headers' => []]];
        yield 'string switch' => [['enabled' => 'false']];
        foreach ([-1, 0, 1.5, '60', 43_201] as $interval) {
            yield 'interval ' . $interval => [['interval' => $interval]];
        }
        foreach (
            [
                'http://host', '/path', 'https://name:password@host', 'https://@host', 'https://host#fragment',
                'https://host/path\\name', 'https://host:65536/', 'https://host:0/', '%env(URL)%',
                'https://host/%env(KEY)%',
                'https://host/<script>', 'https://host/"', 'https://host/?key=%env(KEY)%'
            ] as $url
        ) {
            yield $url => [['source' => $url]];
        }
    }

    /** The same checks apply to links that arrive outside YAML. */
    public function testDownloadUrls(): void
    {
        self::assertTrue(UpdateSettings::validUrl('https://download.example.org/files?file=a%20b&build=1'));
        self::assertFalse(UpdateSettings::validUrl('https://download.example.org/' . str_repeat('x', 2048)));
        self::assertFalse(UpdateSettings::validUrl('javascript:alert(1)'));
    }

    /**
     * Reuse one loader and its file cache across revisions.
     *
     * @param Options|null $options
     */
    private function load(?array $options = null): UpdateSettings
    {
        $yaml = null === $options ? 'connections: []' : Yaml::dump(['settings' => ['updates' => $options]], 4);
        file_put_contents($this->directory . '/gateway.yaml', $yaml);

        return $this->loader->load()->updates;
    }
}
