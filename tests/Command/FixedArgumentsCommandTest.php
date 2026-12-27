<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\DiscoverCommand;
use App\Command\ValidateCommand;
use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\YamlFiles;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\Importer;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Yaml\Yaml;

/** Check fixed inputs across offline validation, selector export and reimport. */
final class FixedArgumentsCommandTest extends TestCase
{
    private const QUERY = ['service' => 'tracker', '--user' => 'alex'];
    private string $directory;
    private ConfigLoader $loader;
    private CommandTester $discover;
    private CommandTester $validate;

    /** Read a local specification and a separately editable selector file with an isolated cache. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path('asterism-fixed-');
        $files = new Filesystem();
        $files->copy(__DIR__ . '/../../docs/examples/issue-filters.yaml', $this->directory . '/api.yaml');
        $files->dumpFile($this->directory . '/gateway.yaml', <<<'YAML'
            settings: {policy: permit}
            users:
              - {id: alex, username: alex, token_hash: '%env(TEST_FIXED_HASH)%'}
            connections:
              - id: tracker
                type: openapi
                prefix: tr
                name: Tracker
                server: https://tracker.example.org/v1
                specs: api.yaml
                tools: [{file: tools.yml}]
            YAML);
        $_SERVER['TEST_FIXED_HASH'] = hash('sha256', 'fixture-fixed');
        $cache = new ArrayAdapter();
        $this->loader = new ConfigLoader(new YamlFiles($this->directory, $cache), 'gateway.yaml');
        $http = new MockHttpClient();
        $discovery = new Discovery(
            new McpUpstream($http),
            new OpenApiUpstream($http),
            $cache,
            new LockFactory(new InMemoryStore()),
            new MockClock(),
        );
        $this->discover = new CommandTester(new DiscoverCommand($this->loader, $discovery));
        $this->validate = new CommandTester(new ValidateCommand($this->loader, new Importer()));
    }

    /** Discard this test's local profile and verifier. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_FIXED_HASH']);
        (new Filesystem())->remove($this->directory);
    }

    /** A selector export must preserve both fixed values and the allowlist across a fresh load. */
    #[TestWith(['yaml'])]
    #[TestWith(['json'])]
    public function testRoundTrip(string $format): void
    {
        $path = $this->directory . '/tools.yml';
        file_put_contents($path, <<<'YAML'
            tools:
              - name: save_filter
                state: hold
                fixed: {project: 424242, body: {limit: 5}}
                expose: [/body/link, /tags]
            YAML);
        self::assertSame(Command::SUCCESS, $this->validate->run([])->statusCode);
        $export = $this->discover->run(self::QUERY + ['--format' => $format]);
        self::assertSame(Command::SUCCESS, $export->statusCode);
        $data = 'json' === $format
            ? json_decode($export->getOutput(), true, flags: JSON_THROW_ON_ERROR)
            : Yaml::parse($export->getOutput());
        $selector = $data['tools'][0];
        self::assertSame('save_filter', $selector['name']);
        self::assertSame('hold', $selector['state']);
        self::assertSame(424242, $selector['fixed']['project']);
        self::assertSame(5, $selector['fixed']['body']['limit']);
        self::assertEqualsCanonicalizing(['/body/link', '/tags'], $selector['expose']);
        file_put_contents($path, $export->getOutput());
        $this->checkReport();
    }

    /** The report describes the caller's inputs, even when the operator export contains private bindings. */
    private function checkReport(): void
    {
        $report = $this->discover->run(self::QUERY + ['--report' => true, '--format' => 'json', '--dry-run' => true]);
        self::assertSame(Command::SUCCESS, $report->statusCode);
        self::assertStringNotContainsString('424242', $report->getOutput());
        $data = json_decode($report->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $tool = $data['tools'][0];
        self::assertSame('tr_save_filter', $tool['name']);
        self::assertSame('hold', $tool['access']);
        self::assertArrayNotHasKey('fixed', $tool);
        self::assertArrayNotHasKey('expose', $tool);
        $schema = $tool['inputSchema'];
        self::assertEqualsCanonicalizing(['body', 'tags'], array_keys($schema['properties']));
        self::assertSame(['body'], $schema['required']);
        $body = $schema['properties']['body'];
        self::assertSame(['link'], array_keys($body['properties']));
        self::assertSame(['link'], $body['required']);
        self::assertSame('uri', $body['properties']['link']['format']);
    }

    /** Validate the fixed values and exposed paths against the local specification before deployment. */
    #[TestWith(['{project: 0, body: {limit: 5}}', '/body/link'])]
    #[TestWith(['{project: 7, body: {limit: 5, typo: 42}}', '/body/link'])]
    #[TestWith(['{project: 7, body: {limit: 5}}', '/body/link, /nonexistent'])]
    public function testInvalidBinding(string $fixed, string $expose): void
    {
        file_put_contents($this->directory . '/tools.yml', <<<YAML
            tools:
              - name: save_filter
                fixed: $fixed
                expose: [$expose]
            YAML);
        $result = $this->validate->run([]);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertStringContainsString('invalid_argument_binding', $result->getOutput());
    }

    /** A typo in the tool name must fail local validation when the target schema is available. */
    public function testMissingBoundTool(): void
    {
        file_put_contents($this->directory . '/tools.yml', 'tools: [{name: unknown, fixed: {project: 7}}]');
        $result = $this->validate->run([]);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertStringContainsString('invalid_argument_binding', $result->getOutput());
    }

    /** A wildcard must never bind unreviewed operations added by a later discovery. */
    #[TestWith(['fixed: {project: 7}'])]
    #[TestWith(['expose: [/tags]'])]
    public function testRejectWildcard(string $option): void
    {
        file_put_contents($this->directory . '/tools.yml', "tools: [{match: 'save_*', $option}]\n");
        $this->expectException(InvalidConfiguration::class);
        $this->loader->load();
    }
}
