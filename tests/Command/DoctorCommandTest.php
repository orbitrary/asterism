<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\DoctorCommand;
use App\Command\ValidateCommand;
use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Discovery\OpenApi\Importer;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Store\NullStore;

/** Run the deployment checks against temporary files and isolated Symfony stores. */
final class DoctorCommandTest extends TestCase
{
    private string $directory;
    private ArrayAdapter $cache;
    private LockFactory $locks;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        (new Filesystem())->dumpFile($this->directory . '/gateway.yaml', <<<'YAML'
            connections:
              - id: private
                name: Private
                prefix: pv
                type: openapi
                server: https://private.example.org
            YAML);
        $this->cache = new ArrayAdapter();
        $this->locks = new LockFactory(new InMemoryStore());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** Remote specifications stay offline and installations without a vault need no data directory. */
    public function testNoVault(): void
    {
        $result = $this->command()->run([]);
        self::assertSame(0, $result->statusCode);
        self::assertStringContainsString('[OK] Configuration', $result->getOutput());
        self::assertStringContainsString('[SKIP] Vault', $result->getOutput());
        self::assertStringNotContainsString('private', $result->getOutput());
        self::assertDirectoryDoesNotExist($this->directory . '/data');
    }

    /** A successful offline report is one JSON object even when the console enables colors. */
    public function testJsonLocalChecks(): void
    {
        $command = $this->command();
        $result = $command->run(['--format' => 'json'], decorated: true);
        self::assertSame(0, $result->statusCode);
        self::assertSame([
            'schema' => 1,
            'status' => 'ok',
            'checks' => [
                'configuration' => ['status' => 'ok'],
                'cache' => ['status' => 'ok'],
                'locks' => ['status' => 'ok'],
                'vault' => ['status' => 'skip', 'hint' => 'Vault. ASTERISM_VAULT_KEYS is unset.'],
            ],
        ], json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        self::assertDirectoryDoesNotExist($this->directory . '/data');
    }

    /** Local failures leave a result for each requested check and block all network probes. */
    public function testJsonLocalFailures(): void
    {
        file_put_contents($this->directory . '/gateway.yaml', 'private: broken');
        $this->locks = new LockFactory(new NullStore());
        $result = $this->command('private-key', true)->run([
            '--format' => 'json', '--provider' => true, '--connectivity' => 'private-service',
            '--catalog' => 'private-service', '--user' => 'private-user',
        ]);
        self::assertSame(1, $result->statusCode);
        $report = json_decode($result->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('fail', $report['status']);
        foreach (['configuration', 'cache', 'locks', 'vault'] as $name) {
            self::assertSame('fail', $report['checks'][$name]['status']);
            self::assertNotEmpty($report['checks'][$name]['hint']);
        }
        foreach (['connectivity', 'provider', 'catalog'] as $name) {
            self::assertSame('skip', $report['checks'][$name]['status']);
            self::assertStringContainsString('local checks', $report['checks'][$name]['hint']);
        }
        self::assertStringNotContainsString('private', $result->getOutput());
        self::assertStringNotContainsString($this->directory, $result->getOutput());
    }

    /** Reject invalid option combinations before checking storage or disclosing the supplied values. */
    public function testInvalidOptions(): void
    {
        $command = $this->command(base64_encode(random_bytes(32)));
        $result = $command->run(['--format' => 'json', '--catalog' => 'private-service']);
        self::assertSame(2, $result->statusCode);
        $report = json_decode($result->getOutput(), flags: JSON_THROW_ON_ERROR);
        self::assertSame('invalid', $report->status);
        self::assertEquals(new \stdClass(), $report->checks);
        self::assertStringContainsString('--user', $report->hint);
        self::assertStringNotContainsString('private', $result->getOutput());
        $result = $command->run(['--format' => 'private-format']);
        self::assertSame(2, $result->statusCode);
        self::assertStringContainsString('text or json', $result->getOutput());
        self::assertStringNotContainsString('private', $result->getOutput());
        self::assertDirectoryDoesNotExist($this->directory . '/data');
    }

    /** Probes remove only their own records and release the lock on every run. */
    public function testRepeatableChecks(): void
    {
        $key = base64_encode(random_bytes(32));
        $vault = new Vault($this->directory . '/data', $key);
        $vault->put('fixture', 'persistent', ['private-token']);
        $record = glob($this->directory . '/data/*.vault')[0];
        $before = file_get_contents($record);
        $this->cache->save($this->cache->getItem('unrelated')->set('cached'));
        $command = $this->command($key);
        foreach (range(1, 2) as $run) {
            $result = $command->run([]);
            self::assertSame(0, $result->statusCode);
            self::assertStringContainsString('[OK] Vault', $result->getOutput());
            self::assertStringNotContainsString($key, $result->getOutput());
            self::assertStringNotContainsString('private-token', $result->getOutput());
        }
        self::assertSame('cached', $this->cache->getItem('unrelated')->get());
        self::assertSame(['unrelated'], array_keys($this->cache->getValues()));
        self::assertSame($before, file_get_contents($record));
        self::assertSame([$record], glob($this->directory . '/data/*.vault'));
        self::assertSame([], glob($this->directory . '/data/*/*.vault'));
    }

    /** A bad local specification must not hide independent failures or print operator data. */
    public function testReportEveryFailure(): void
    {
        file_put_contents($this->directory . '/gateway.yaml', "\n    specs: private.yaml\n", FILE_APPEND);
        file_put_contents($this->directory . '/private.yaml', 'invalid: document');
        $this->locks = new LockFactory(new NullStore());
        $result = $this->command('private-key', true)->run([]);
        self::assertSame(1, $result->statusCode);
        foreach (['Configuration', 'Application cache', 'Lock store', 'Vault'] as $name) {
            self::assertStringContainsString('[FAIL] ' . $name, $result->getOutput());
        }
        self::assertStringContainsString('asterism:validate', $result->getOutput());
        self::assertStringNotContainsString('private', $result->getOutput());
        self::assertDirectoryDoesNotExist($this->directory . '/data');
    }

    /** Valid key material alone cannot establish that the account may access storage. */
    public function testUnsafeDirectory(): void
    {
        mkdir($this->directory . '/data');
        chmod($this->directory . '/data', 0755);
        $result = $this->command(base64_encode(random_bytes(32)))->run([]);
        self::assertSame(1, $result->statusCode);
        self::assertStringContainsString('[FAIL] Vault', $result->getOutput());
        self::assertStringNotContainsString($this->directory, $result->getOutput());
        self::assertSame(0755, fileperms($this->directory . '/data') & 0777);
    }

    /** Keep the loader cache separate so the probe's cleanup can be checked in isolation. */
    private function command(?string $key = null, bool $discardWrites = false): CommandTester
    {
        $vault = new Vault($this->directory . '/data', $key);
        $loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'gateway.yaml', $vault);

        return new CommandTester(new DoctorCommand(
            new ValidateCommand($loader, new Importer()),
            $discardWrites ? new NullAdapter() : $this->cache,
            $this->locks,
            $vault,
            null !== $key,
            static fn () => throw new \LogicException('Unexpected network probe.'),
        ));
    }
}
