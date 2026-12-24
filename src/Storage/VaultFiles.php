<?php

declare(strict_types=1);

namespace App\Storage;

/** Local Linux storage. Only the Vault passes hashed names to these file operations. */
final class VaultFiles
{
    private bool $locked = false;

    /** Keep one private directory for durable data, with two queues for expiring records. */
    public function __construct(private readonly string $directory)
    {
    }

    /** Serialize short local actions. Nested calls through this instance reuse the same directory lock. */
    public function locked(callable $action, bool $maintenance = false): mixed
    {
        if ($this->locked) {
            return $action();
        }
        clearstatcache(true);
        if ($maintenance && !is_dir($this->directory) && !is_link($this->directory)) {
            return null;
        }
        $this->ensure($this->directory);
        $lock = @fopen($this->directory, 'rb') ?: throw new StorageFailure('storage_unavailable');
        try {
            if (!@flock($lock, $maintenance ? LOCK_EX | LOCK_NB : LOCK_EX, $blocked)) {
                return $maintenance && $blocked ? null : throw new StorageFailure('storage_lock_failed');
            }
            $this->prepare($lock);
            $this->locked = true;

            return $action();
        } finally {
            $this->locked = false;
            fclose($lock);
        }
    }

    /**
     * Require the directory we locked and opened to be the one still at the configured path.
     *
     * @param resource $lock
     */
    private function prepare($lock): void
    {
        clearstatcache(true);
        $opened = fstat($lock);
        $actual = @lstat($this->directory);
        if (!$opened || !$actual || $opened['ino'] !== $actual['ino'] || $opened['dev'] !== $actual['dev']) {
            throw new StorageFailure('storage_unsafe_path');
        }
        foreach (['/current', '/next'] as $queue) {
            $this->ensure($this->directory . $queue);
        }
        // A killed writer can leave one encrypted staging file. It was never committed.
        $temp = $this->directory . '/.pending';
        if ($this->exists($temp, true) && !@unlink($temp)) {
            throw new StorageFailure('storage_write_failed');
        }
    }

    /** Do not follow symlinks, silently change existing permissions or create missing ancestors. */
    private function ensure(string $path): void
    {
        if (!is_dir($path) && realpath(dirname($path)) === dirname($path)) {
            @mkdir($path, 0700);
        }
        $stat = @lstat($path);
        if (
            !$stat || realpath($path) !== $path || 0040700 !== ($stat['mode'] & 0177777)
            || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())
        ) {
            throw new StorageFailure('storage_unsafe_path');
        }
    }

    /** Reject links, devices and readable-by-others files before opening or replacing an entry. */
    private function exists(string $path, bool $staging = false): bool
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat) {
            return false;
        }
        // A crash before chmod can leave an empty staging file with the process default mode.
        if (
            0100000 !== ($stat['mode'] & 0170000)
            || (!$staging && 0600 !== ($stat['mode'] & 07777))
            || 1 !== $stat['nlink']
            || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())
        ) {
            throw new StorageFailure('storage_unsafe_path');
        }

        return true;
    }

    /** A record has one location even when expiry changes. Ambiguous copies fail closed. */
    private function locate(string $name): ?string
    {
        $found = null;
        foreach (['/', '/current/', '/next/'] as $bucket) {
            $path = $this->directory . $bucket . $name;
            if ($this->exists($path)) {
                if (null !== $found) {
                    throw new StorageFailure('storage_invalid_record');
                }
                $found = $path;
            }
        }

        return $found;
    }

    /** A corrupt record is different from a missing one. Limit reads before authentication. */
    public function read(string $name): ?string
    {
        $path = $this->locate($name);
        if (null === $path) {
            return null;
        }
        $record = @file_get_contents($path, length: VaultCipher::MAX_BYTES + 1);
        if (false === $record || strlen($record) > VaultCipher::MAX_BYTES) {
            throw new StorageFailure('storage_invalid_record');
        }

        return $record;
    }

    /** Stage in the same private directory. Publish only after a complete, flushed write. */
    public function write(string $name, string $record, bool $expires): void
    {
        $path = $this->locate($name);
        $destination = $this->directory . ($expires ? '/next/' : '/') . $name;
        // Move before replacement so even an interrupted change of expiry leaves only the previous record.
        if (null !== $path && $path !== $destination && !@rename($path, $destination)) {
            throw new StorageFailure('storage_write_failed');
        }
        $temp = $this->directory . '/.pending';
        $file = @fopen($temp, 'xb') ?: throw new StorageFailure('storage_write_failed');
        try {
            if (
                !@chmod($temp, 0600) || @fwrite($file, $record) !== strlen($record)
                || !@fsync($file) || !@rename($temp, $destination)
            ) {
                throw new StorageFailure('storage_write_failed');
            }
        } finally {
            fclose($file);
            @unlink($temp);
        }
    }

    /** Delete only a validated regular file, under the same lock as its read. */
    public function remove(string $name): void
    {
        $path = $this->locate($name);
        if (null !== $path && !@unlink($path)) {
            throw new StorageFailure('storage_write_failed');
        }
    }

    /**
     * Read no more than one batch. Defer survivors and new writes until the current pass ends.
     *
     * @return list<string>
     */
    public function batch(int $limit): array
    {
        $batch = [];
        foreach (['/current', '/next'] as $bucket) {
            foreach ($this->entries($bucket) as $name) {
                $batch[] = $name;
                if (count($batch) >= $limit) {
                    break;
                }
            }
            if ($batch) {
                if ('/next' === $bucket) {
                    if (!@rename($this->directory . '/next', $this->directory . '/current')) {
                        throw new StorageFailure('storage_write_failed');
                    }
                    $this->ensure($this->directory . '/next');
                }
                break;
            }
        }

        return $batch;
    }

    /** Requeue an authenticated record without rewriting its payload. */
    public function defer(string $name): void
    {
        if (!@rename($this->directory . '/current/' . $name, $this->directory . '/next/' . $name)) {
            throw new StorageFailure('storage_write_failed');
        }
    }

    /**
     * Snapshot names before rotation, since replacing a record can change directory iteration order.
     *
     * @return list<string>
     */
    public function all(): array
    {
        return [...$this->entries(''), ...$this->entries('/current'), ...$this->entries('/next')];
    }

    /**
     * Iterate without sorting or loading the entire directory for request-time cleanup.
     *
     * @return \Generator<int, string>
     */
    private function entries(string $bucket): \Generator
    {
        $dir = @opendir($this->directory . $bucket) ?: throw new StorageFailure('storage_unavailable');
        try {
            while (false !== ($name = readdir($dir))) {
                if ('.' === $name || '..' === $name || ('' === $bucket && in_array($name, ['current', 'next'], true))) {
                    continue;
                }
                if (!preg_match('/\A[a-f0-9]{64}\.vault\z/', $name)) {
                    throw new StorageFailure('storage_unsafe_path');
                }
                yield $name;
            }
        } finally {
            closedir($dir);
        }
    }
}
