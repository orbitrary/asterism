<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\AssistantSettings;
use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Validate disclosure settings and reload boundaries without contacting a model.
 *
 * @phpstan-type Options array<string, scalar|array<array-key, string>|null>
 */
final class AssistantConfigTest extends TestCase
{
    private const ENABLED = [
        'enabled' => true,
        'endpoint' => 'https://model.example.org:8443/v1/chat/completions',
        'model' => 'local/guide:latest',
    ];
    private const KEY = '%env(ASTERISM_TEST_ASSISTANT_KEY)%';
    private string $path;
    private ConfigLoader $loader;
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->path = TemporaryDirectory::path();
        (new Filesystem())->mkdir($this->path . '/config/context');
        $this->cache = new ArrayAdapter();
        $this->loader = new ConfigLoader(new YamlFiles($this->path . '/config', $this->cache), 'gateway.yaml');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['ASTERISM_TEST_ASSISTANT_KEY']);
        (new Filesystem())->remove($this->path);
    }

    /** Absent or disabled settings must not require either external input to exist. */
    public function testExplicitOptIn(): void
    {
        file_put_contents($this->path . '/config/gateway.yaml', "settings: {}\n");
        self::assertNull($this->loader->load()->assistant);
        $optional = ['api_key' => self::KEY, 'context_file' => 'missing.txt'];
        self::assertNull($this->load($optional));
        self::assertNull($this->load(['enabled' => false] + $optional));
        $assistant = $this->load(self::ENABLED);
        self::assertSame(self::ENABLED['endpoint'], $assistant->endpoint);
        self::assertSame(self::ENABLED['model'], $assistant->model);
        self::assertNull($assistant->apiKey);
        self::assertSame([], $assistant->groupMap);
        self::assertSame([], $assistant->deniedSummaries);
        self::assertSame('', $assistant->context);
        self::assertSame(1_048_576, $assistant->maxPromptBytes);
        self::assertNull($assistant->maxCandidates);
        self::assertFalse($assistant->inlineTool);
        self::assertNull($assistant->reasoningEffort);
    }

    /** An explicit count opts into ranking and keeps the original shortlist budget. */
    public function testCatalogModes(): void
    {
        $full = $this->load(self::ENABLED + ['max_candidates' => 'all', 'max_prompt_bytes' => 4_194_304]);
        self::assertNull($full->maxCandidates);
        self::assertSame(4_194_304, $full->maxPromptBytes);
        $limited = $this->load(self::ENABLED + ['max_candidates' => 32]);
        self::assertSame(32, $limited->maxCandidates);
        self::assertSame(65_536, $limited->maxPromptBytes);
    }

    /** An explicit "none" is distinct from leaving the effort up to the provider. */
    public function testModelOptions(): void
    {
        $settings = $this->load(self::ENABLED + ['inline_tool' => true, 'reasoning_effort' => 'none']);
        self::assertTrue($settings->inlineTool);
        self::assertSame('none', $settings->reasoningEffort);
        foreach (['low', 'medium', 'high', 'xhigh', 'max'] as $effort) {
            self::assertSame($effort, $this->load(self::ENABLED + ['reasoning_effort' => $effort])->reasoningEffort);
        }
    }

    /** Keep resolved secrets and notes out of the cached YAML, and preserve each previous snapshot. */
    public function testReloadWithUnchangedYaml(): void
    {
        $file = $this->path . '/config/context/help.md';
        file_put_contents($file, "# Hinweise für Lager A\n");
        $_SERVER['ASTERISM_TEST_ASSISTANT_KEY'] = 'fixture-token-1';
        $first = $this->load(self::ENABLED + [
            'api_key' => self::KEY, 'context_file' => 'context/help.md',
            'group_map' => ['cn=staff,ou=site' => 'Readers', '1007' => 'Staff', '01007' => 'Reviewers'],
            'denied_summaries' => ['inv_List-items.v2' => 'List inventory.'],
            'max_prompt_bytes' => 4096, 'max_candidates' => 100,
        ]);
        $_SERVER['ASTERISM_TEST_ASSISTANT_KEY'] = 'fixture-token-2';
        file_put_contents($file, "# Hinweise für Lager B\n");
        $second = $this->loader->load()->assistant;
        self::assertSame('fixture-token-1', $first->apiKey);
        self::assertSame('fixture-token-2', $second->apiKey);
        self::assertSame("# Hinweise für Lager A\n", $first->context);
        self::assertSame("# Hinweise für Lager B\n", $second->context);
        self::assertSame('Readers', $second->groupMap['cn=staff,ou=site']);
        self::assertSame('Staff', $second->groupMap['1007']);
        self::assertSame('Reviewers', $second->groupMap['01007']);
        self::assertSame(['inv_List-items.v2' => 'List inventory.'], $second->deniedSummaries);
        self::assertSame(4096, $second->maxPromptBytes);
        self::assertSame(100, $second->maxCandidates);
        $cached = serialize($this->cache->getValues());
        self::assertStringNotContainsString('fixture-token-', $cached);
        self::assertStringNotContainsString('Hinweise', $cached);
    }

    /** The context limit counts encoded bytes and applies again on every read. */
    public function testContextByteLimit(): void
    {
        $file = $this->path . '/config/help.txt';
        $limit = str_repeat('ü', 16_384);
        file_put_contents($file, $limit);
        self::assertSame($limit, $this->load(self::ENABLED + ['context_file' => 'help.txt'])->context);
        file_put_contents($file, $limit . '!');
        $this->expectException(InvalidConfiguration::class);
        $this->loader->load();
    }

    /** Validate both the configured filename and the resolved path, including the target extension. */
    #[TestWith(['../outside.md'])]
    #[TestWith(['escape.md'])]
    #[TestWith(['disguised.txt'])]
    #[TestWith(['binary.md'])]
    #[TestWith(['gateway.yaml'])]
    #[TestWith(['missing.txt'])]
    public function testContextConfinement(string $file): void
    {
        file_put_contents($this->path . '/outside.md', 'Outside the configuration directory.');
        symlink($this->path . '/outside.md', $this->path . '/config/escape.md');
        symlink($this->path . '/config/gateway.yaml', $this->path . '/config/disguised.txt');
        file_put_contents($this->path . '/config/binary.md', "\xC3\x28");

        $this->expectException(InvalidConfiguration::class);
        $this->load(self::ENABLED + ['context_file' => $file]);
    }

    /**
     * Invalid endpoint or disclosure settings cannot become a request snapshot.
     *
     * @param Options $settings
     */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettings(array $settings): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->load($settings);
    }

    /** @return iterable<string, array{Options}> */
    public static function invalidSettings(): iterable
    {
        yield 'endpoint required' => [['enabled' => true, 'model' => 'guide']];
        yield 'model required' => [['enabled' => true, 'endpoint' => self::ENABLED['endpoint']]];
        yield 'unknown key' => [['enabled' => false, 'headers' => []]];
        yield 'non-boolean switch' => [['enabled' => 'true'] + self::ENABLED];
        yield 'non-boolean inline tool' => [self::ENABLED + ['inline_tool' => 'false']];
        yield 'unknown effort' => [self::ENABLED + ['reasoning_effort' => 'automatic']];
        yield 'null effort' => [self::ENABLED + ['reasoning_effort' => null]];
        foreach (
            [
                'http://host', '/path', 'https://name:password@host', 'https://host?key=value', 'https://host#fragment',
                'https://host/path\\name', 'https://host:65536/', 'https://host:0/'
            ] as $url
        ) {
            yield $url => [['endpoint' => $url] + self::ENABLED];
        }
        foreach (
            [
                ['model' => '   '], ['model' => str_repeat('x', 257)], ['model' => "line\nbreak"],
                ['api_key' => 'plaintext'], ['api_key' => self::KEY], ['api_key' => '%env(HTTP_ASSISTANT_KEY)%'],
                ['group_map' => ['staff']], ['group_map' => ['staff' => ' ']],
                ['group_map' => [str_repeat('g', 513) => 'x']],
                ['group_map' => array_fill_keys(range(1, 129), 'label')],
                ['denied_summaries' => ['plain' => 'No prefix']], ['denied_summaries' => ['a_*' => 'Glob']],
                ['denied_summaries' => ['a_name' => str_repeat('x', 513)]],
                ['denied_summaries' => array_fill_keys(array_map(static fn ($n) => 'a_' . $n, range(1, 513)), 'text')],
                ['max_prompt_bytes' => 4095], ['max_prompt_bytes' => 4_194_305], ['max_candidates' => 'auto'],
                ['max_candidates' => null], ['max_candidates' => 0], ['max_candidates' => 101],
            ] as $index => $input
        ) {
            yield array_key_first($input) . ' ' . $index => [$input + self::ENABLED];
        }
    }

    /** A valid environment reference still needs a usable bearer value. */
    public function testUnsafeKey(): void
    {
        $_SERVER['ASTERISM_TEST_ASSISTANT_KEY'] = 'invalid token';
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('Invalid assistant API key.');
        $this->load(self::ENABLED + ['api_key' => self::KEY]);
    }

    /**
     * Render a deployment fixture and resolve a new snapshot through the standard loader.
     *
     * @param Options $settings
     */
    private function load(array $settings): ?AssistantSettings
    {
        file_put_contents(
            $this->path . '/config/gateway.yaml',
            Yaml::dump(['settings' => ['assistant' => $settings]], 8)
        );

        return $this->loader->load()->assistant;
    }
}
