<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

/** Build isolated fixture paths under the physical system temporary directory. */
final class TemporaryDirectory
{
    /** Resolve only the existing parent. Each test controls directory creation, permissions and cleanup. */
    public static function path(string $prefix = 'asterism-'): string
    {
        $root = realpath(sys_get_temp_dir());
        if (false === $root || !is_dir($root)) {
            throw new \RuntimeException('The system temporary directory is unavailable.');
        }

        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
    }
}
