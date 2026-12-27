<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Command\VaultRotateCommand;
use App\Storage\StorageFailure;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise real local files with temporary keys and an isolated clock. */
final class VaultTest extends TestCase
{
    private Vault $vault;
    private MockClock $clock;
    private string $path;
    private string $key;

    protected function setUp(): void
    {
        $this->path = TemporaryDirectory::path();
        $this->key = base64_encode(random_bytes(32));
        $this->clock = new MockClock('@1700000000');
        $this->vault = new Vault($this->path, $this->key, $this->clock);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->path);
    }

    /** No state on disk or usable derived keys without a complete key ring. */
    public function testMissingOrInvalidKeys(): void
    {
        foreach ([null, '', 'not-base64', base64_encode('too short'), $this->key . ',?'] as $keys) {
            $vault = new Vault($this->path, $keys);
            self::assertFalse($vault->configured());
            $vault->cleanup();
            try {
                $vault->get('test', 'record');
                self::fail('An unavailable vault must fail closed.');
            } catch (StorageFailure $error) {
                self::assertSame('storage_not_configured', $error->getMessage());
            }
        }
        self::assertDirectoryDoesNotExist($this->path);
    }

    /** A truncated staging file represents a process that died before its atomic rename. */
    public function testInterruptedWriteAndPersistence(): void
    {
        $value = ['token' => 'private-token', 'list' => [null, true, 1.0, ['field' => 'value']]];
        $this->vault->put('tokens', '../opaque-identifier', $value);
        $file = glob($this->path . '/*.vault')[0];
        self::assertSame(0700, fileperms($this->path) & 0777);
        self::assertSame(0600, fileperms($file) & 0777);
        self::assertStringNotContainsString('opaque-identifier', $file);
        self::assertStringNotContainsString('private-token', file_get_contents($file));
        file_put_contents($this->path . '/.pending', 'partial');
        $later = new Vault($this->path, $this->key, $this->clock);
        self::assertSame($value, $later->get('tokens', '../opaque-identifier'));
        self::assertFileDoesNotExist($this->path . '/.pending');
        $later->put('tokens', '../opaque-identifier', ['replacement']);
        self::assertSame(['replacement'], $this->vault->pull('tokens', '../opaque-identifier'));
        self::assertNull($later->pull('tokens', '../opaque-identifier'));
        $later->delete('tokens', '../opaque-identifier');
    }

    /** A previous-key record remains readable, with its original expiry, after key retirement. */
    public function testKeyRotation(): void
    {
        $this->vault->put('tokens', 'a', ['permanent']);
        $this->vault->put('codes', 'b', ['temporary'], 1700000001);
        $key = base64_encode(random_bytes(32));
        $transition = new Vault($this->path, $key . ',' . $this->key, $this->clock);
        self::assertSame(['permanent'], $transition->get('tokens', 'a'));
        self::assertSame(32, strlen($transition->derive('purpose')));
        self::assertNotSame($transition->derive('purpose'), $transition->derive('other'));
        self::assertNotSame($transition->derive('purpose'), $this->vault->derive('purpose'));
        $io = new SymfonyStyle(new ArrayInput([]), $output = new BufferedOutput());
        self::assertSame(0, (new VaultRotateCommand($transition))($io));
        self::assertStringContainsString('Re-encrypted 2', $output->fetch());
        $retired = new Vault($this->path, $key, $this->clock);
        self::assertSame(0, $retired->rotate());
        self::assertSame($transition->derive('purpose'), $retired->derive('purpose'));
        self::assertSame(['temporary'], $retired->get('codes', 'b'));
        $this->clock->sleep(1);
        self::assertNull($retired->get('codes', 'b'));
        self::assertSame(['permanent'], $retired->get('tokens', 'a'));
        self::assertSame(1, (new VaultRotateCommand($this->vault))($io));
        self::assertStringNotContainsString($this->key, $output->fetch());
    }

    /** Two finite queues prevent long-lived records at the start of a directory from hiding expired ones. */
    public function testCleanupIsBoundedAndMakesProgress(): void
    {
        foreach (range(1, 5) as $index) {
            $this->vault->put('codes', (string) $index, ['temporary'], 1700000001);
        }
        $this->clock->sleep(1);
        $this->vault->cleanup(2);
        self::assertCount(3, glob($this->path . '/*/*.vault'));
        $this->vault->put('codes', 'later', ['live'], 1700000004);
        $this->vault->cleanup(3);
        self::assertCount(1, glob($this->path . '/*/*.vault'));
        $this->vault->cleanup(3);
        self::assertSame(['live'], $this->vault->get('codes', 'later'));
        $this->clock->sleep(3);
        self::assertNull($this->vault->pull('codes', 'later'));
    }

    /** A callback can read and write under its lock. An exception releases the lock. */
    public function testNestedLocksAndFailure(): void
    {
        try {
            $this->vault->locked('group', function () {
                $this->vault->put('test', 'a', ['unchanged']);
                $this->vault->put('test', 'a', [str_repeat('x', 262144)]);
            });
            self::fail('Oversized replacement was accepted.');
        } catch (StorageFailure $error) {
            self::assertSame('storage_invalid_data', $error->getMessage());
        }
        self::assertSame(['unchanged'], (new Vault($this->path, $this->key))->get('test', 'a'));
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeChanges(): iterable
    {
        foreach (
            [
                'modify', 'truncate', 'oversize', 'swap', 'link', 'hardlink', 'permissions', 'directory', 'staging'
            ] as $change
        ) {
            yield $change => [$change];
        }
    }

    /** Corruption, replacement across namespaces and filesystem links must never be treated as a miss. */
    #[DataProvider('unsafeChanges')]
    public function testRejectUnsafeChange(string $change): void
    {
        $this->vault->put('test', 'id', ['private']);
        $file = glob($this->path . '/*.vault')[0];
        $this->vault->put('other', 'id', ['other']);
        $other = array_values(array_diff(glob($this->path . '/*.vault'), [$file]))[0];
        $bytes = file_get_contents($file);
        match ($change) {
            'modify' => file_put_contents($file, ~$bytes[0] . substr($bytes, 1)),
            'truncate' => file_put_contents($file, 'partial'),
            'oversize' => file_put_contents($file, str_repeat('x', 300000)),
            'swap' => copy($other, $file),
            'link' => unlink($file) && symlink($other, $file),
            'hardlink' => link($file, $this->path . '/alias'),
            'permissions' => chmod($file, 0644),
            'directory' => rmdir($this->path . '/next') && symlink($this->path . '/current', $this->path . '/next'),
            'staging' => symlink($file, $this->path . '/.pending'),
            default => self::fail('Unknown vault change.'),
        };
        $this->expectException(StorageFailure::class);
        $this->vault->pull('test', 'id');
    }
}
