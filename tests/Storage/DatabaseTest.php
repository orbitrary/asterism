<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Account\Accounts;
use App\Storage\Database;
use App\Storage\Installation;
use App\Storage\StorageFailure;
use App\Storage\Vault;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** Installation, persistence across kernels and non-destructive migration from encrypted file storage. */
final class DatabaseTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/asterism-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testBootstrapReusesPrivateKeysAndHonorsOverrides(): void
    {
        $environment = $_ENV;
        $server = $_SERVER;
        try {
            $_ENV['APP_SECRET'] = $_SERVER['APP_SECRET'] = '';
            unset($_ENV['ASTERISM_VAULT_KEYS'], $_SERVER['ASTERISM_VAULT_KEYS']);
            $dir = $this->root . '/private';
            Installation::initialize($dir);
            $secret = $_ENV['APP_SECRET'];
            $keys = $_ENV['ASTERISM_VAULT_KEYS'];
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $secret);
            self::assertSame(32, strlen(base64_decode($keys, true)));
            self::assertSame(0700, fileperms($dir) & 0777);
            self::assertSame(0600, fileperms("$dir/APP_SECRET") & 0777);
            self::assertSame(0600, fileperms("$dir/ASTERISM_VAULT_KEYS") & 0777);
            $_ENV['APP_SECRET'] = $_SERVER['APP_SECRET'] = '';
            $_ENV['ASTERISM_VAULT_KEYS'] = $_SERVER['ASTERISM_VAULT_KEYS'] = '';
            Installation::initialize($dir);
            self::assertSame($secret, $_ENV['APP_SECRET']);
            self::assertSame($keys, $_ENV['ASTERISM_VAULT_KEYS']);
            $_ENV['APP_SECRET'] = 'explicit-secret';
            Installation::initialize($dir);
            self::assertSame('explicit-secret', $_ENV['APP_SECRET']);
            self::assertSame($secret, trim(file_get_contents("$dir/APP_SECRET")));
            file_put_contents("$dir/APP_SECRET", 'damaged');
            $_ENV['APP_SECRET'] = $_SERVER['APP_SECRET'] = '';
            $this->expectExceptionMessage('storage_invalid_record');
            Installation::initialize($dir);
        } finally {
            $_ENV = $environment;
            $_SERVER = $server;
        }
    }

    public function testSqliteIsPrivateAndChangesAreAtomic(): void
    {
        $db = new Database($this->root . '/storage');
        $db->put('value', 'old');
        $path = $this->root . '/storage/asterism.sqlite';
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0700, fileperms(dirname($path)) & 0777);
        try {
            $db->transaction(function () use ($db) {
                $db->put('value', 'new');
                (new Accounts($db))->bootstrap('admin@example.org');
                throw new \DomainException('test');
            });
        } catch (\DomainException $error) {
            self::assertSame('test', $error->getMessage());
        }
        $next = new Database($this->root, 'sqlite:' . $path);
        self::assertSame('old', $next->get('value'));
        self::assertNull($next->get('founder'));
        self::assertSame([], (new Accounts($next))->users());
        $next->put('schema', 'newer');
        $this->expectExceptionMessage('database_unknown_version');
        (new Database($this->root . '/storage'))->connection();
    }

    public function testLegacyVaultRequiresTheOriginalKeysAndMigratesOnlyOnce(): void
    {
        $clock = new MockClock();
        $key = base64_encode(random_bytes(32));
        $new = base64_encode(random_bytes(32));
        $path = $this->root . '/old';
        $db = new Database($this->root . '/storage');
        $legacy = new Vault($path, $key, $clock);
        $legacy->put('test', 'one', ['secret' => 'private-test-value']);
        $legacy->put('test', 'two', ['expiring'], $clock->now()->getTimestamp() + 10);
        try {
            (new Vault($path, $new, $clock, $db))->get('test', 'one');
            self::fail('Migrated without the original key.');
        } catch (StorageFailure) {
            self::assertNull($db->get('vault-imported'));
            self::assertSame(0, (int) $db->run('SELECT COUNT(*) FROM asterism_vault')->fetchColumn());
        }
        $sql = new Vault($path, "$new,$key", $clock, $db);
        self::assertSame(['secret' => 'private-test-value'], $sql->get('test', 'one'));
        self::assertStringNotContainsString('private-test-value', serialize(
            $db->run('SELECT * FROM asterism_vault')->fetchAll()
        ));
        self::assertSame(2, $sql->rotate());
        $current = new Vault($path, $new, $clock, $db);
        self::assertSame(['secret' => 'private-test-value'], $current->pull('test', 'one'));
        self::assertSame(['secret' => 'private-test-value'], $legacy->get('test', 'one'));
        self::assertNull((new Vault($path, $key, $clock, $db))->get('test', 'one'));
        $clock->sleep(11);
        $current->cleanup();
        self::assertSame(0, (int) $db->run('SELECT COUNT(*) FROM asterism_vault')->fetchColumn());
    }

    public function testFirstVaultReadCanBeRetriedAfterAnOuterTransactionRollsBack(): void
    {
        $key = base64_encode(random_bytes(32));
        $path = $this->root . '/old';
        $db = new Database($this->root . '/storage');
        (new Vault($path, $key))->put('test', 'one', ['original']);
        $vault = new Vault($path, $key, database: $db);
        try {
            $db->transaction(function () use ($vault) {
                self::assertSame(['original'], $vault->get('test', 'one'));
                throw new \DomainException('Rollback first access');
            });
        } catch (\DomainException) {
            self::assertNull($db->get('vault-imported'));
        }
        self::assertSame(['original'], $vault->get('test', 'one'));
        self::assertSame('1', $db->get('vault-imported'));
    }

    public function testUnsafeDefaultDatabaseIsRejected(): void
    {
        $other = $this->root . '/elsewhere';
        file_put_contents($other, 'unchanged');
        symlink($other, $this->root . '/asterism.sqlite');
        try {
            (new Database($this->root))->connection();
            self::fail('A symbolic link was followed.');
        } catch (StorageFailure $error) {
            self::assertSame('storage_unsafe_path', $error->getMessage());
            self::assertSame('unchanged', file_get_contents($other));
        }
    }

    public function testUnsupportedDsnDoesNotLeakSecrets(): void
    {
        $this->expectExceptionMessage('database_unsupported');
        (new Database($this->root, 'unrecognized:password=synthetic'))->connection();
    }
}
