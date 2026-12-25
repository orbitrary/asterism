<?php

declare(strict_types=1);

namespace App\Storage;

/** Bootstrap independent installation keys. Never write into dotenv files or a deployment archive. */
final class Installation
{
    /** Environment values win. Concurrent workers must agree on the very first value. */
    public static function initialize(string $directory): void
    {
        foreach (['APP_SECRET', 'ASTERISM_VAULT_KEYS'] as $name) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            if (is_string($value) && '' !== trim($value)) {
                continue;
            }
            $_ENV[$name] = $_SERVER[$name] = self::key($directory, $name);
        }
    }

    /** Serialize creation on the directory. Reject damaged key material instead of replacing it. */
    private static function key(string $directory, string $name): string
    {
        self::directory($directory);
        $lock = @fopen($directory, 'r') ?: throw new StorageFailure('storage_lock_failed');
        $path = "$directory/$name";
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new StorageFailure('storage_lock_failed');
            }
            clearstatcache(true, $path);
            if (!file_exists($path) && !is_link($path)) {
                $key = 'APP_SECRET' === $name ? bin2hex(random_bytes(32)) : base64_encode(random_bytes(32));
                $temp = tempnam($directory, '.key-');
                if (!$temp || !chmod($temp, 0600) || !file_put_contents($temp, "$key\n") || !rename($temp, $path)) {
                    throw new StorageFailure('storage_write_failed');
                }
            }
            self::file($path);
            if ((fileperms($path) & 0077) || filesize($path) > 128) {
                throw new StorageFailure('storage_unsafe_path');
            }
            $key = trim((string) file_get_contents($path));
            $pattern = 'APP_SECRET' === $name ? '/^[a-f0-9]{64}$/D' : '~^[A-Za-z0-9+/]{43}=$~D';

            return preg_match($pattern, $key) ? $key : throw new StorageFailure('storage_invalid_record');
        } finally {
            fclose($lock);
        }
    }

    /** Create the default file before PDO can apply the process's potentially permissive umask. */
    public static function sqlite(string $directory): string
    {
        self::directory($directory);
        $path = "$directory/asterism.sqlite";
        if (!file_exists($path) && ($file = @fopen($path, 'xb'))) {
            fclose($file);
        }
        self::file($path);
        if ((fileperms($path) & 0077) && !@chmod($path, 0600)) {
            throw new StorageFailure('storage_unsafe_path');
        }

        return 'sqlite:' . $path;
    }

    /** Refuse links, special files and another user's records before opening them. */
    private static function file(string $path): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (
            !$stat || 0100000 !== ($stat['mode'] & 0170000) || 1 !== $stat['nlink']
            || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())
        ) {
            throw new StorageFailure('storage_unsafe_path');
        }
    }

    /** Keep database and key directories private even under a permissive development umask. */
    public static function directory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new StorageFailure('storage_unavailable');
        }
        clearstatcache(true, $path);
        if (
            is_link($path) || 0700 !== (fileperms($path) & 0777)
            || (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())
        ) {
            throw new StorageFailure('storage_unsafe_path');
        }
    }
}
