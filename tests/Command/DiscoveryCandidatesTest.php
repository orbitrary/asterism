<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\DiscoverCommand;
use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Tests\Fixtures\TemporaryDirectory;
use App\Tests\Fixtures\Upstreams;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Yaml\Yaml;

/** Review names outside the selected catalog without changing the deployed selectors or diff baseline. */
final class DiscoveryCandidatesTest extends TestCase
{
    private const QUERY = ['service' => 'git', '--user' => 'alex', '--candidates' => true];
    private string $directory;
    private Upstreams $upstreams;
    private CommandTester $tester;

    /** Keep discovery, cache and credentials local to each command invocation sequence. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path('asterism-review-');
        (new Filesystem())->mkdir($this->directory);
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', 'fixture-review');
        $clock = new MockClock();
        $cache = new ArrayAdapter();
        $this->upstreams = new Upstreams($clock);
        $http = $this->upstreams->client();
        $discovery = new Discovery(
            new McpUpstream($http),
            new OpenApiUpstream($http),
            $cache,
            new LockFactory(new InMemoryStore()),
            $clock
        );
        $loader = new ConfigLoader(new YamlFiles($this->directory, $cache), 'gateway.yaml');
        $this->tester = new CommandTester(new DiscoverCommand($loader, $discovery));
    }

    /** Remove the temporary service configuration and verifier. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        (new Filesystem())->remove($this->directory);
    }

    /** The current allowlist stays authoritative even after a regular refresh replaces the diff baseline. */
    public function testCandidateReview(): void
    {
        $this->configure(['tools' => [['match' => 'list_*']]]);
        $expected = ['candidates' => [['name' => 'create_issue']], 'unsupported' => []];
        $first = $this->tester->run(self::QUERY);
        self::assertSame(Command::SUCCESS, $first->statusCode);
        self::assertSame($expected, Yaml::parse($first->getOutput()));
        $diff = $this->tester->run(['service' => 'git', '--user' => 'alex', '--diff' => true]);
        self::assertSame(['list_issues'], Yaml::parse($diff->getOutput())['added']);
        $again = $this->tester->run([
            '--user' => 'alex',
            '--candidates' => true,
            '--format' => 'json',
            '--dry-run' => true
        ]);
        self::assertSame(['git' => $expected], json_decode($again->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Explicit tool decisions and automatic selection never count as unreviewed names.
     *
     * @param list<array<string, string>> $selectors
     */
    #[TestWith([[]])]
    #[TestWith([[['name' => 'list_issues'], ['name' => 'create_issue', 'policy' => 'hidden']]])]
    #[TestWith([[['name' => 'list_issues'], ['match' => 'create_*', 'policy' => 'deny']]])]
    #[TestWith([[['name' => 'list_issues'], ['name' => 'create_issue', 'state' => 'hold']]])]
    public function testAlreadyCovered(array $selectors): void
    {
        $this->configure(['tools' => $selectors]);
        $result = $this->tester->run(self::QUERY);
        self::assertSame(Command::SUCCESS, $result->statusCode, $result->getOutput());
        self::assertSame(['candidates' => [], 'unsupported' => []], Yaml::parse($result->getOutput()));
    }

    /**
     * A single permitted tool does not authorize inspection of the rest of the upstream.
     *
     * @param array{policy?: string, permit?: list<string>} $policy
     */
    #[TestWith([['policy' => 'deny']])]
    #[TestWith([['policy' => 'hidden']])]
    #[TestWith([['permit' => ['maintainers']]])]
    public function testNoServiceAccess(array $policy): void
    {
        $this->configure($policy + ['tools' => [['name' => 'list_issues', 'policy' => 'permit']]]);
        $result = $this->tester->run(self::QUERY);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertSame(0, $this->upstreams->requests);
        self::assertStringNotContainsString('create_issue', $result->getOutput());
    }

    /** Report only safe reason codes when an unselected operation cannot be imported. */
    public function testUnsupportedOpenApi(): void
    {
        $source = file_get_contents(__DIR__ . '/../../docs/examples/issues.yaml');
        file_put_contents($this->directory . '/api.yaml', str_replace('maxLength: 160', 'pattern: abc', $source));
        $this->configure([
            'type' => 'openapi',
            'specs' => 'api.yaml',
            'tools' => [['name' => 'list_issues']],
            'state' => 'hold'
        ]);
        $result = $this->tester->run(self::QUERY);
        self::assertSame(Command::SUCCESS, $result->statusCode, $result->getOutput());
        self::assertSame(['candidates' => [], 'unsupported' => [
            ['name' => 'create_issue', 'reason' => 'unsupported_upstream_schema'],
        ]], Yaml::parse($result->getOutput()));
    }

    /** Partial pagination and ambiguous selectors must never produce a partial candidate list. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testIncompleteReview(bool $failure): void
    {
        $this->upstreams->failSecondPage = $failure;
        $this->configure(['tools' => [['name' => 'create_issue'], ['match' => 'create_*']]]);
        $result = $this->tester->run(self::QUERY);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertStringNotContainsString('list_issues', $result->getOutput());
    }

    /** Reject conflicting output formats before fetching any listing. */
    #[TestWith(['--diff'])]
    #[TestWith(['--report'])]
    public function testExclusiveModes(string $option): void
    {
        $result = $this->tester->run(self::QUERY + [$option => true]);
        self::assertSame(Command::INVALID, $result->statusCode);
        self::assertSame(0, $this->upstreams->requests);
    }

    /**
     * Reuse the same service and caller as the command export tests.
     *
     * @param array{tools: list<array<string, string>>, ...} $service
     */
    private function configure(array $service): void
    {
        $config = Yaml::parseFile(__DIR__ . '/../Fixtures/mcp.yaml');
        $config['connections'][0] = $service + $config['connections'][0];
        file_put_contents(
            $this->directory . '/gateway.yaml',
            Yaml::dump($config, 8, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE)
        );
    }
}
