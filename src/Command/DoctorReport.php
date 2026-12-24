<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Stream text as probes finish or emit a single JSON document with stable check IDs. */
final class DoctorReport
{
    private const CHECKS = [
        'configuration' => ['Configuration', 'Run asterism:validate for details.'],
        'cache' => ['Application cache', 'Check cache permissions and available space.'],
        'locks' => ['Lock store', 'Check LOCK_DSN and lock permissions.'],
        'vault' => ['Vault', 'Check ASTERISM_VAULT_KEYS and var/data permissions.'],
        'connectivity' => ['Upstream reachability (HEAD)', 'Check service visibility, URL and TLS.'],
        'provider' => ['Login provider', 'Check the configured provider, its endpoints and TLS.'],
        'catalog' => ['Catalog', 'Check access and run asterism:discover with --report --dry-run.'],
    ];

    /** @var array<string, array{status: 'ok'|'fail'|'skip', hint?: string}> */
    private array $checks = [];

    public function __construct(private readonly OutputInterface $output, private readonly bool $json)
    {
    }

    /**
     * Report static hints only. Provider responses can trigger exceptions or type errors.
     *
     * @param key-of<self::CHECKS> $id
     * @param callable(): bool $probe
     */
    public function check(string $id, callable $probe): void
    {
        try {
            $passed = $probe();
        } catch (\Throwable) {
            $passed = false;
        }
        [$label, $hint] = self::CHECKS[$id];
        $this->checks[$id] = $passed ? ['status' => 'ok'] : ['status' => 'fail', 'hint' => $hint];
        if (!$this->json) {
            $this->output->writeln($passed ? "<info>[OK]</info> $label" : "<error>[FAIL]</error> $label. $hint");
        }
    }

    /**
     * Keep each requested check in JSON even when a group of checks shares one explanation.
     *
     * @param key-of<self::CHECKS> ...$ids
     */
    public function skip(string $reason, string ...$ids): void
    {
        foreach ($ids as $id) {
            $this->checks[$id] = ['status' => 'skip', 'hint' => $reason];
        }
        if (!$this->json) {
            $this->output->writeln('[SKIP] ' . $reason);
        }
    }

    /** An optional check may be skipped without failing the deployment. */
    public function passed(): bool
    {
        return !array_any($this->checks, static fn (array $check) => 'fail' === $check['status']);
    }

    /** Match the process exit code to the same result used for automation. */
    public function finish(?string $usageError = null): int
    {
        $status = null !== $usageError ? 'invalid' : ($this->passed() ? 'ok' : 'fail');
        if ($this->json) {
            $data = ['schema' => 1, 'status' => $status, 'checks' => (object) $this->checks];
            if (null !== $usageError) {
                $data['hint'] = $usageError;
            }
            $this->output->writeln(json_encode($data, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } elseif (null !== $usageError) {
            $this->output->writeln($usageError);
        }

        return match ($status) {
            'ok' => Command::SUCCESS,
            'fail' => Command::FAILURE,
            'invalid' => Command::INVALID,
        };
    }
}
