<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\YamlDocument;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

/** Read reviewed files in isolation and detect changes without a new loader or a cache reset. */
final class FragmentLoaderTest extends TestCase
{
    private const MAIN = 'settings: {config: {}}';
    private const REMOTE = '{id: repo, name: Repository, prefix: git, type: mcp, server: https://git.example.org}';

    private string $directory;
    private string $fragments;
    private ConfigLoader $loader;
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $this->fragments = $this->directory . '/asterism/fragments';
        (new Filesystem())->mkdir($this->directory);
        file_put_contents($this->directory . '/main.yaml', self::MAIN);
        $this->cache = new ArrayAdapter();
        $this->loader = new ConfigLoader(new YamlFiles($this->directory, $this->cache), 'main.yaml');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** Existing profiles ignore the directory until enabled. Only direct, non-hidden YAML files count. */
    public function testOptIn(): void
    {
        self::assertSame([], $this->loader->load()->connections);
        (new Filesystem())->mkdir($this->fragments . '/staging');
        foreach (['.draft.yml', 'draft.yml.tmp', 'staging/test.yaml'] as $name) {
            file_put_contents("$this->fragments/$name", 'incomplete');
        }
        file_put_contents($this->fragments . '/service.yaml', 'connections: [' . self::REMOTE . ']');
        file_put_contents($this->directory . '/main.yaml', 'settings: {}');
        self::assertSame([], $this->loader->load()->connections);
        file_put_contents($this->directory . '/main.yaml', self::MAIN);
        self::assertSame(['repo'], array_keys($this->loader->load()->connections));
    }

    /** An alias and a workflow may sort before the connection that they depend on. */
    public function testCrossReferencesAndRefresh(): void
    {
        (new Filesystem())->mkdir($this->fragments);
        $alias = $this->fragments . '/alias.yaml';
        $rule = 'service: repo' . "\n" . 'tools: [{name: ready, alias_of: check, description: Verify}]';
        file_put_contents($alias, $rule);
        file_put_contents($this->fragments . '/service.yml', 'connections: [' . self::REMOTE . ']');
        file_put_contents($this->fragments . '/published.yml', <<<'YAML'
            tools: [{prefix: ops, name: status, description: Check, steps: [{id: get, tool: git_ready}]}]
            YAML);
        $services = $this->loader->load()->connections;
        self::assertTrue($services['root-ops']->published);
        self::assertNotNull($services['repo']->discovery->select('ready'));
        self::assertNull($services['repo']->discovery->select('check'));
        self::assertCount(4, $this->cache->getValues());
        file_put_contents($alias, str_replace('Verify', 'Review', $rule));
        self::assertSame('Review', $this->loader->load()->connections['repo']->discovery->description('ready', ''));
        self::assertCount(5, $this->cache->getValues());
        unlink($this->fragments . '/published.yml');
        self::assertArrayNotHasKey('root-ops', $this->loader->load()->connections);
    }

    /** A service in an include can receive additional tools in deterministic file order. */
    public function testExtendIncludedService(): void
    {
        (new Filesystem())->mkdir($this->fragments);
        file_put_contents($this->directory . '/main.yaml', self::MAIN . "\nconnections: [{file: part.yaml}]");
        file_put_contents($this->directory . '/part.yaml', <<<'YAML'
            connections:
              - id: web
                name: Website
                prefix: web
                type: http
                server: https://www.example.org
                tools: [{name: ping, description: Ping, method: GET, path: /ping}]
            YAML);
        foreach (['news', 'home'] as $name) {
            file_put_contents(
                "$this->fragments/$name.yml",
                "service: web\ntools: [{name: $name, description: Read, method: GET, path: /$name}]"
            );
        }
        self::assertSame(
            ['web_ping', 'web_home', 'web_news'],
            array_keys($this->loader->load()->connections['web']->tools)
        );
        unlink($this->fragments . '/news.yml');
        self::assertSame(['web_ping', 'web_home'], array_keys($this->loader->load()->connections['web']->tools));
    }

    /** Virtual service extensions use qualified workflow steps and keep the existing prefix. */
    public function testVirtualService(): void
    {
        (new Filesystem())->mkdir($this->fragments);
        file_put_contents($this->directory . '/main.yaml', self::MAIN . "\nconnections: [" . self::REMOTE . ']');
        file_put_contents($this->fragments . '/workflow.yaml', <<<'YAML'
            connections:
              - id: audit
                name: Audit
                prefix: log
                type: virtual
                tools: [{name: names, description: Names, steps: [{id: get, tool: git_list}]}]
            YAML);
        file_put_contents($this->fragments . '/tool.yml', <<<'YAML'
            service: audit
            tools: [{name: full, description: Full, steps: [{id: get, tool: log_names}]}]
            YAML);
        self::assertArrayHasKey('log_full', $this->loader->load()->connections['audit']->tools);
    }

    /** Only one self-contained service, tool or selector may be proposed in a fragment. */
    #[DataProvider('invalidDocuments')]
    public function testDraftRejection(string $yaml): void
    {
        $this->expectException(InvalidConfiguration::class);
        YamlDocument::parse($yaml, 'fragment');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDocuments(): iterable
    {
        yield 'scalar' => ['x'];
        yield 'include' => ['connections: [{file: other.yaml}]'];
        yield 'nested include' => ['connections: [' . substr(self::REMOTE, 0, -1) . ', tools: [{file: other.yaml}]}]'];
        yield 'service include' => ["service: repo\ntools: [{file: other.yaml}]"];
        yield 'settings' => ['settings: {policy: permit}'];
        yield 'multiple' => ["service: repo\ntools: [{name: get}, {name: set}]"];
        yield 'extra fields' => ["service: repo\ntools: [{name: get}]\nhelp: [X]"];
        yield 'invalid service' => ["service: ../repo\ntools: [{name: get}]"];
        yield 'object as list' => ["service: repo\ntools: {}"];
        yield 'target for a connection' => ["service: repo\nconnections: [" . self::REMOTE . ']'];
        yield 'empty' => ['connections: []'];
    }

    /** Attachments must be valid for the active target type even when the fragment itself is cached. */
    public function testServiceChange(): void
    {
        (new Filesystem())->mkdir($this->fragments);
        file_put_contents($this->fragments . '/tool.yml', "service: repo\ntools: [{name: lookup}]");
        $main = $this->directory . '/main.yaml';
        file_put_contents($main, self::MAIN . "\nconnections: [" . self::REMOTE . ']');
        self::assertNotNull($this->loader->load()->connections['repo']->discovery->select('lookup'));
        file_put_contents($main, self::MAIN . <<<'YAML'

            connections:
              - id: repo
                name: Repo
                prefix: git
                type: virtual
                tools: [{name: one, description: Test, steps: [{id: base, tool: git_one}]}]
            YAML);
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('tool.yml');
        $this->loader->load();
    }

    /** Fail closed on dangling extensions and links, even inside the same configuration directory. */
    #[DataProvider('invalidSources')]
    public function testInvalidSource(string $kind): void
    {
        (new Filesystem())->mkdir($this->directory . '/asterism');
        if ('directory' === $kind) {
            mkdir($this->directory . '/empty');
            symlink($this->directory . '/empty', $this->fragments);
        } else {
            mkdir($this->fragments);
            $file = $this->fragments . '/tool.yaml';
            if ('file' === $kind) {
                file_put_contents($this->directory . '/allowed.yml', 'connections: [' . self::REMOTE . ']');
                symlink($this->directory . '/allowed.yml', $file);
            } else {
                file_put_contents($file, "service: missing\ntools: [{name: lookup}]");
            }
        }
        $this->expectException(InvalidConfiguration::class);
        $this->loader->load();
    }

    /** @return iterable<array{string}> */
    public static function invalidSources(): iterable
    {
        yield ['directory'];
        yield ['file'];
        yield ['unknown target'];
    }
}
