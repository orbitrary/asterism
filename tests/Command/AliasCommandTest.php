<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\DiscoverCommand;
use App\Command\ValidateCommand;
use App\Configuration\ConfigLoader;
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

/** Compare offline validation, operation reports and selector exports for several names of one endpoint. */
final class AliasCommandTest extends TestCase
{
    private const QUERY = ['service' => 'git', '--user' => 'alex'];
    private const ALIASES = <<<'YAML'
        tools:
          - name: daily
            alias_of: create_issue
            description: Daily review
            deny: [suspended]
            fixed: {project: internal}
            expose: [/body/title]
          - {name: weekly, alias_of: create_issue, description: Weekly review, state: hold}
        YAML;
    private string $directory;
    private string $source;
    private CommandTester $discover;
    private CommandTester $validate;

    /** Keep configuration and raw listing snapshots private to this test. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path('asterism-alias-');
        $files = new Filesystem();
        $this->source = file_get_contents(__DIR__ . '/../../docs/examples/issues.yaml');
        $files->dumpFile($this->directory . '/issues.yaml', $this->source);
        $config = file_get_contents(__DIR__ . '/../Fixtures/mcp.yaml');
        $service = "type: openapi\n    specs: issues.yaml\n    tools: [{file: tools.yml}]";
        $config = str_replace('type: mcp', $service, $config);
        $files->dumpFile($this->directory . '/gateway.yaml', $config);
        $files->dumpFile($this->directory . '/tools.yml', self::ALIASES);
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', 'fixture-review');
        $cache = new ArrayAdapter();
        $loader = new ConfigLoader(new YamlFiles($this->directory, $cache), 'gateway.yaml');
        $http = new MockHttpClient();
        $discovery = new Discovery(
            new McpUpstream($http),
            new OpenApiUpstream($http),
            $cache,
            new LockFactory(new InMemoryStore()),
            new MockClock(),
        );
        $this->discover = new CommandTester(new DiscoverCommand($loader, $discovery));
        $this->validate = new CommandTester(new ValidateCommand($loader, new Importer()));
    }

    /** Discard the temporary fixture. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        (new Filesystem())->remove($this->directory);
    }

    /** Reimport every alias and its target restrictions, also when a glob becomes an exact selector. */
    #[TestWith(['yaml', false])]
    #[TestWith(['json', true])]
    public function testRoundTrip(string $format, bool $direct): void
    {
        $file = $this->directory . '/tools.yml';
        $expected = Yaml::parse(self::ALIASES)['tools'];
        if ($direct) {
            file_put_contents($file, "\n  - {match: 'create_*', state: hold}\n", FILE_APPEND);
            array_unshift($expected, ['name' => 'create_issue', 'state' => 'hold']);
        }
        self::assertSame(Command::SUCCESS, $this->validate->run([])->statusCode);
        $export = $this->discover->run(self::QUERY + ['--format' => $format]);
        self::assertSame(Command::SUCCESS, $export->statusCode, $export->getOutput());
        $rows = 'yaml' === $format
            ? Yaml::parse($export->getOutput())
            : json_decode($export->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals($expected, $rows['tools']);
        file_put_contents($file, $export->getOutput());
        $report = $this->report('--report');
        self::assertSame(
            $direct ? ['gh_create_issue', 'gh_daily', 'gh_weekly'] : ['gh_daily', 'gh_weekly'],
            array_column($report['tools'], 'name')
        );
        $access = $direct ? ['hold', 'hold', 'hold'] : ['permit', 'hold'];
        self::assertSame($access, array_column($report['tools'], 'access'));
        self::assertStringNotContainsString('internal', json_encode($report, JSON_THROW_ON_ERROR));
    }

    /** A contract change affects both aliases. A reviewed target never reappears as an unselected candidate. */
    public function testChanges(): void
    {
        self::assertSame([['name' => 'list_issues']], $this->report('--candidates')['candidates']);
        self::assertSame(['daily', 'weekly'], $this->report('--diff')['added']);
        $spec = $this->directory . '/issues.yaml';
        file_put_contents($spec, str_replace('maxLength: 160', 'maxLength: 80', $this->source));
        self::assertSame(['daily', 'weekly'], $this->report('--diff')['changed']);
        file_put_contents($spec, str_replace('maxLength: 160', 'pattern: abc', $this->source));
        self::assertSame(['daily', 'weekly'], array_column($this->report('--report')['unsupported'], 'name'));
        self::assertSame([], $this->report('--candidates')['unsupported']);
    }

    /** Reject misspelled, colliding, ambiguous or incomplete aliases during local validation. */
    #[TestWith(['{name: test, alias_of: missing, description: Typo}'])]
    #[TestWith(['{name: list_issues, alias_of: create_issue, description: Collision}'])]
    #[TestWith(['{name: test, alias_of: create_issue, description: Error, fixed: {unknown: x}}'])]
    #[TestWith(['{name: test, alias_of: create_issue}'])]
    #[TestWith(['{name: test, description: Invalid}'])]
    #[TestWith(["{match: 'save_*', alias_of: create_issue, description: Invalid}"])]
    #[TestWith(["{name: test, alias_of: 'create_*', description: Invalid}"])]
    public function testInvalidAlias(string $selector): void
    {
        file_put_contents($this->directory . '/tools.yml', "tools: [$selector]");
        self::assertSame(Command::FAILURE, $this->validate->run([])->statusCode);
    }

    /** @return array<string, mixed> Decode a machine-readable report or fail on a command error. */
    private function report(string $option): array
    {
        $run = $this->discover->run(self::QUERY + [$option => true, '--format' => 'json']);
        self::assertSame(Command::SUCCESS, $run->statusCode, $run->getOutput());

        return json_decode($run->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
