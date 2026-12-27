<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\YamlFiles;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise real includes with an isolated cache and no live secrets. */
final class ConfigLoaderTest extends TestCase
{
    private string $directory;
    private ArrayAdapter $cache;
    private ConfigLoader $loader;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $files = new Filesystem();
        $files->mkdir($this->directory . '/asterism');
        $examples = __DIR__ . '/../../docs/examples/';
        $files->copy($examples . 'asterism.yaml', $this->directory . '/asterism.yaml');
        $files->copy($examples . 'weather.yaml', $this->directory . '/asterism/weather.yaml');
        $this->cache = new ArrayAdapter();
        $this->loader = new ConfigLoader(new YamlFiles($this->directory, $this->cache), 'asterism.yaml');
        $_SERVER['ASTERISM_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
        unset($_SERVER['ASTERISM_ALEX_HASH']);
    }

    /** Unusable confirmation settings must fail before the first call, including rules on included tools. */
    #[TestWith([false, true, 'session_ttl: 3600'])]
    #[TestWith([true, false, 'request_ttl: 300'])]
    #[TestWith([true, true, 'session_ttl: 0'])]
    #[TestWith([true, true, 'request_ttl: -1'])]
    #[TestWith([true, true, 'binding: token'])]
    public function testInvalidConfirmation(bool $origin, bool $vault, string $setting): void
    {
        file_put_contents($this->directory . '/asterism.yaml', <<<YAML
            settings: {confirmation: { $setting }}
            connections:
              - id: weather
                name: Weather
                prefix: wt
                type: mcp
                server: https://weather.example.org
                tools: [{file: rule.yaml}]
            YAML);
        file_put_contents($this->directory . '/rule.yaml', 'tools: [{name: clear, state: confirm}]');
        $loader = new ConfigLoader(
            new YamlFiles($this->directory, $this->cache),
            'asterism.yaml',
            $vault ? new Vault($this->directory . '/vault', base64_encode(random_bytes(32))) : null,
            $origin ? 'https://gateway.example.org' : null,
        );
        $this->expectException(InvalidConfiguration::class);
        $loader->load();
    }

    /** A rotated verifier must take effect even if all files are cached. */
    public function testAuthenticationAndRotation(): void
    {
        $config = $this->loader->load();
        $header = 'Bearer ' . str_repeat('a', 40);
        self::assertSame('alex', $config->authenticate($header)?->username);
        self::assertNull($config->authenticate('Basic ' . str_repeat('a', 40)));
        $_SERVER['ASTERISM_ALEX_HASH'] = hash('sha256', str_repeat('b', 40));
        self::assertNull($this->loader->load()->authenticate($header));
    }

    /** A nested edit replaces only the changed file's cache entry. */
    public function testSelectiveRefresh(): void
    {
        $path = $this->directory . '/asterism/weather.yaml';
        $original = file_get_contents($path);
        file_put_contents($path, "tools: [{file: shared.yaml}]");
        file_put_contents($this->directory . '/shared.yaml', $original);
        self::assertArrayHasKey('wt_forecast', $this->loader->load()->connections['weather']->tools);
        self::assertCount(3, $this->cache->getValues());
        file_put_contents($this->directory . '/shared.yaml', str_replace('forecast', 'rainfall', $original));
        $tools = $this->loader->load()->connections['weather']->tools;
        self::assertArrayHasKey('wt_rainfall', $tools);
        self::assertArrayNotHasKey('wt_forecast', $tools);
        self::assertCount(4, $this->cache->getValues());

        file_put_contents($this->directory . '/shared.yaml', $original . "    policy: typo\n");
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('shared.yaml');
        $this->loader->load();
    }

    /** Diagnose contradictory field constraints in the source file, including nested includes. */
    public function testInvalidInputContract(): void
    {
        $path = $this->directory . '/asterism/weather.yaml';
        $original = file_get_contents($path);
        $this->loader->load();
        file_put_contents($path, str_replace('minLength: 1', 'minLength: 101', $original));
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('asterism/weather.yaml');
        $this->loader->load();
    }

    /** Reject escapes even when the file exists through a symlink. */
    public function testSpecSymlink(): void
    {
        symlink(__DIR__ . '/../Fixtures/mcp.yaml', $this->directory . '/redirect.yaml');
        $this->expectException(InvalidConfiguration::class);
        (new YamlFiles($this->directory, $this->cache))->specification('redirect.yaml');
    }

    /** Budget changes apply on the next configuration read without a container rebuild. */
    public function testDiscoveryTimeout(): void
    {
        self::assertSame(10, $this->loader->load()->discoveryTimeout);
        file_put_contents($this->directory . '/asterism.yaml', <<<'YAML'
            settings: {discovery_timeout: 4.0}
            connections:
              - {id: test, name: Test, prefix: ts, type: mcp, server: https://example.org, discovery: {interval: 1.0}}
            YAML);
        $config = $this->loader->load();
        self::assertSame(4, $config->discoveryTimeout);
        self::assertSame(1, $config->connections['test']->discovery->minutes);
    }

    /** Operator-provided selector files must never switch a filtered service to unrestricted discovery. */
    public function testEmptyIncludedSelection(): void
    {
        $base = <<<'YAML'
            settings: {policy: permit}
            connections:
              - id: git
                type: mcp
                name: Git
                prefix: gh
                server: https://git.example.org/mcp
            YAML;
        $path = $this->directory . '/asterism.yaml';
        foreach (['', "\n    tools: []"] as $all) {
            file_put_contents($path, $base . $all);
            self::assertNotNull($this->loader->load()->connections['git']->discovery->select('create'));
        }

        file_put_contents($path, $base . "\n    tools: [{file: selection.yaml}]");
        file_put_contents($this->directory . '/selection.yaml', 'tools: [{file: reviewed.yaml}]');
        file_put_contents($this->directory . '/reviewed.yaml', 'tools: [{name: read}]');
        self::assertNull($this->loader->load()->connections['git']->discovery->select('create'));

        file_put_contents($this->directory . '/reviewed.yaml', 'tools: []');
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('Empty tool selection for git');
        $this->loader->load();
    }

    /** Invalid files must never silently become permissive. */
    #[DataProvider('invalidFiles')]
    public function testInvalidConfig(string $yaml): void
    {
        file_put_contents($this->directory . '/asterism.yaml', $yaml);
        $this->expectException(InvalidConfiguration::class);
        $this->loader->load();
    }

    /** @return iterable<string, array{string}> */
    public static function invalidFiles(): iterable
    {
        yield 'unknown key' => ['settings: {polciy: permit}'];
        yield 'unbounded discovery' => ['settings: {discovery_timeout: 0}'];
        yield 'fractional discovery' => ['settings: {discovery_timeout: 1.5}'];
        yield 'excessive discovery' => ['settings: {discovery_timeout: 31}'];
        yield 'wrong structure' => ['connections: {}'];
        yield 'cycle' => ['users: [{file: asterism.yaml}]'];
        yield 'traversal' => ['users: [{file: ../outside.yaml}]'];
        yield 'plaintext' => ["users: [{id: a, username: alex, token_hash: plaintext}]"];
        $tool = '{name: one, description: One, method: GET, path: /one}';
        $base = 'prefix: git, type: http, name: Git, server: https://git.example.org';
        yield 'duplicate prefix' => ["connections: [{id: a, $base, tools: [$tool]}, {id: b, $base, tools: [$tool]}]"];
        yield 'duplicate tool' => ["connections: [{id: a, $base, tools: [$tool, $tool]}]"];
        $api = 'id: web, name: Web, prefix: web, server: https://api.example.org';
        yield 'spec URL' => ["connections: [{ $api, type: openapi, specs: https://other.example.org/openapi.json}]"];
        yield 'network path' => ["connections: [{ $api, type: openapi, specs: //other.example.org/openapi.json}]"];
        yield 'traversal spec' => ["connections: [{ $api, type: openapi, specs: /../openapi.json}]"];
        yield 'missing spec' => ["connections: [{ $api, type: openapi, specs: missing.json}]"];
        yield 'specs on MCP' => ["connections: [{ $api, type: mcp, specs: /openapi.json}]"];
        yield 'invalid connection' => ["connections: [{ $api, type: openapi, policy: allow}]"];
        yield 'untrusted path' => [
            "connections: [{id: a, $base, tools: [" . str_replace('/one', '//host', $tool) . ']}]',
        ];
    }
}
