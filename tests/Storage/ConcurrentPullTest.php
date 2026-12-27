<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Storage\Database;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Two separate PHP processes must never receive the same one-time grant. */
final class ConcurrentPullTest extends TestCase
{
    /** Release both readers only after they have loaded the same vault configuration. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOneWinner(bool $database): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('Process creation is disabled.');
        }
        $directory = TemporaryDirectory::path();
        mkdir($directory, 0700);
        $db = $database ? new Database($directory . '/storage') : null;
        $vault = new Vault($directory . '/legacy', base64_encode(str_repeat('x', 32)), database: $db);
        $program = <<<'PHP'
            require 'vendor/autoload.php';
            $db = $argv[2] ? new App\Storage\Database($argv[1] . '/storage') : null;
            $vault = new App\Storage\Vault($argv[1] . '/legacy', base64_encode(str_repeat('x', 32)), database: $db);
            echo "ready\n";
            fgets(STDIN);
            echo null === $vault->pull('grant', 'one') ? 'miss' : 'hit';
            PHP;
        $readers = [];
        try {
            $vault->put('grant', 'one', ['pending']);
            for ($n = 0; $n < 2; ++$n) {
                $process = proc_open([PHP_BINARY, '-r', $program, $directory, (string) (int) $database], [
                    0 => ['pipe', 'r'], 1 => ['pipe', 'w'],
                ], $pipes, dirname(__DIR__, 2));
                self::assertIsResource($process);
                $readers[] = [$process, ...$pipes];
                self::assertSame("ready\n", fgets($pipes[1]));
            }
            foreach ($readers as [, $input]) {
                fwrite($input, "go\n");
            }
            $results = [];
            foreach ($readers as [, , $output]) {
                $results[] = stream_get_contents($output);
            }
            self::assertEqualsCanonicalizing(['hit', 'miss'], $results);
        } finally {
            foreach ($readers as [$process, $input, $output]) {
                fclose($input);
                fclose($output);
                proc_close($process);
            }
            (new Filesystem())->remove($directory);
        }
    }
}
