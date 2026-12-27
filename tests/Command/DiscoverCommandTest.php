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
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use App\Tests\Fixtures\Upstreams;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Yaml\Yaml;

/** Exercise the operator workflow without changing the project's YAML files. */
final class DiscoverCommandTest extends TestCase
{
    private string $directory;
    private ConfigLoader $loader;
    private CommandTester $tester;
    private const INPUT = ['service' => 'git', '--user' => 'alex'];

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        (new Filesystem())->copy(__DIR__ . '/../Fixtures/mcp.yaml', $this->directory . '/mcp.yaml');
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        $clock = new MockClock();
        $cache = new ArrayAdapter();
        $http = (new Upstreams($clock))->client();
        $upstream = new McpUpstream($http);
        $discovery = new Discovery(
            $upstream,
            new OpenApiUpstream($http),
            $cache,
            new LockFactory(new InMemoryStore()),
            $clock
        );
        $vault = new Vault($this->directory . '/vault', base64_encode(random_bytes(32)));
        $this->loader = new ConfigLoader(
            new YamlFiles($this->directory, $cache),
            'mcp.yaml',
            $vault,
            'https://gateway.example.org',
        );
        $this->tester = new CommandTester(new DiscoverCommand($this->loader, $discovery));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        (new Filesystem())->remove($this->directory);
    }

    /** A dry run must not change the baseline for the next diff. */
    public function testExportAndDiff(): void
    {
        $input = self::INPUT + ['--format' => 'json', '--diff' => true];
        $first = $this->tester->run($input + ['--dry-run' => true]);
        self::assertSame(0, $first->statusCode);
        self::assertSame(['create_issue', 'list_issues'], json_decode($first->getOutput(), true)['added']);
        self::assertSame($first->getOutput(), $this->tester->run($input)->getOutput());
        self::assertSame([], json_decode($this->tester->run($input)->getOutput(), true)['added']);
    }

    /** Unscoped exports always map service IDs to reports, even with no visible services or ID "0". */
    #[TestWith(['json', true])]
    #[TestWith(['yaml', true])]
    #[TestWith(['json', false])]
    #[TestWith(['yaml', false])]
    public function testServiceMap(string $format, bool $visible): void
    {
        $path = $this->directory . '/mcp.yaml';
        $id = $visible ? "id: '0'" : "id: '0'\n    policy: hidden";
        file_put_contents($path, str_replace('id: git', $id, file_get_contents($path)));
        $report = $this->tester->run(['--format' => $format, '--user' => 'alex']);
        self::assertSame(0, $report->statusCode);
        $data = 'json' === $format
            ? json_decode($report->getOutput(), flags: JSON_THROW_ON_ERROR)
            : Yaml::parse($report->getOutput(), Yaml::PARSE_OBJECT_FOR_MAP);
        self::assertInstanceOf(\stdClass::class, $data);
        if ($visible) {
            self::assertCount(2, $data->{'0'}->tools);
        } else {
            self::assertSame([], (array) $data);
        }
    }

    /** Preserve inherited restrictions when saving a glob as explicit names. */
    #[TestWith(['hold'])]
    #[TestWith(['confirm'])]
    public function testReimport(string $state): void
    {
        $this->addSelectors("    tools: [{match: 'list_*', state: $state}]\n");
        $result = $this->tester->run(self::INPUT);
        self::assertSame(0, $result->statusCode);
        self::assertSame(
            ['tools' => [['name' => 'list_issues', 'state' => $state]]],
            Yaml::parse($result->getOutput())
        );
        file_put_contents($this->directory . '/tools.yaml', $result->getOutput());
        $this->addSelectors("    tools: [{file: tools.yaml}]\n");
        $options = $this->loader->load()->connections['git']->discovery;
        self::assertSame($state, $options->select('list_issues')->state());
        self::assertNull($options->select('create_issue'));
    }

    /** An empty allowlist would turn on automatic discovery at the next deployment. */
    public function testEmptyExportFailsClosed(): void
    {
        $this->addSelectors("    tools: [{name: missing}]\n");
        $result = $this->tester->run(self::INPUT);
        self::assertNotSame(0, $result->statusCode);
        self::assertStringNotContainsString('tools:', $result->getOutput());
    }

    /** A single permit list cannot preserve independent wildcard and exact group requirements. */
    public function testExportRefusesToFlattenGroupRules(): void
    {
        $path = $this->directory . '/mcp.yaml';
        $profile = Yaml::parseFile($path);
        $profile['users'][0]['groups'] = ['developers', 'reviewers'];
        $profile['connections'][0]['tools'] = [['match' => 'list_*', 'permit' => ['developers']]];
        $profile['connections'][0]['discovery']['groups']['list_issues'] = ['permit' => ['reviewers']];
        file_put_contents($path, Yaml::dump($profile, 8));

        $report = $this->tester->run(self::INPUT + ['--report' => true, '--dry-run' => true]);
        self::assertSame(0, $report->statusCode);
        self::assertSame(['gh_list_issues'], array_column(Yaml::parse($report->getOutput())['tools'], 'name'));

        $export = $this->tester->run(self::INPUT);
        self::assertSame(1, $export->statusCode);
        self::assertStringContainsString('full definition export', $export->getOutput());
        self::assertStringNotContainsString('tools:', $export->getOutput());
    }

    /** A local document has offline diagnostics. A remote document needs discovery. */
    public function testOfflineValidation(): void
    {
        $validate = new CommandTester(new ValidateCommand($this->loader, new Importer()));
        $file = $this->directory . '/mcp.yaml';
        $config = str_replace('type: mcp', 'type: openapi', file_get_contents($file));
        file_put_contents($file, $config);
        self::assertSame(0, $validate->run([])->statusCode);

        $spec = $this->directory . '/api.yaml';
        file_put_contents($file, $config . "    specs: api.yaml\n");
        file_put_contents($spec, 'invalid: document');
        $failure = $validate->run([]);
        self::assertSame(1, $failure->statusCode);
        self::assertStringContainsString('api.yaml: invalid_openapi', $failure->getOutput());

        $original = file_get_contents(__DIR__ . '/../../docs/examples/issues.yaml');
        file_put_contents($spec, str_replace('maxLength: 160', 'pattern: abc', $original));
        $warning = $validate->run([]);
        self::assertSame(0, $warning->statusCode);
        self::assertStringContainsString('skipped 1 operation', $warning->getOutput());
        file_put_contents($file, "    tools: [{name: list_issues}]\n", FILE_APPEND);
        self::assertStringNotContainsString('skipped', $validate->run([])->getOutput());
    }

    /** Diagnostics respect selection and policy even when a contract cannot be imported. */
    public function testReportAndChangedContracts(): void
    {
        $spec = $this->directory . '/api.yaml';
        $original = file_get_contents(__DIR__ . '/../../docs/examples/issues.yaml');
        file_put_contents($spec, $original);
        $config = str_replace(
            'type: mcp',
            "type: openapi\n    specs: api.yaml",
            file_get_contents($this->directory . '/mcp.yaml')
        );
        file_put_contents($this->directory . '/mcp.yaml', $config);
        $this->tester->run(self::INPUT);
        file_put_contents($spec, str_replace('maxLength: 160', 'maxLength: 80', $original));
        $diff = $this->tester->run(self::INPUT + ['--diff' => true, '--dry-run' => true]);
        self::assertSame(['create_issue'], Yaml::parse($diff->getOutput())['changed']);
        file_put_contents($spec, str_replace('maxLength: 160', 'pattern: abc', $original));
        $report = $this->tester->run(self::INPUT + ['--report' => true, '--format' => 'json']);
        $data = json_decode($report->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['gh_list_issues'], array_column($data['tools'], 'name'));
        self::assertSame([['name' => 'create_issue', 'reason' => 'unsupported_upstream_schema']], $data['unsupported']);
        file_put_contents(
            $this->directory . '/mcp.yaml',
            $config . "    tools: [{name: create_issue, policy: hidden}, {name: list_issues}]\n"
        );
        $safe = $this->tester->run(self::INPUT + ['--report' => true]);
        self::assertSame(0, $safe->statusCode);
        self::assertSame([], Yaml::parse($safe->getOutput())['unsupported']);
        self::assertStringNotContainsString('create_issue', $safe->getOutput());
    }

    /** Replace the selector section in the temporary fixture. */
    private function addSelectors(string $selectors): void
    {
        file_put_contents(
            $this->directory . '/mcp.yaml',
            file_get_contents(__DIR__ . '/../Fixtures/mcp.yaml') . $selectors
        );
    }
}
