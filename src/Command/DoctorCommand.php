<?php

declare(strict_types=1);

namespace App\Command;

use App\Configuration\GatewayConfig;
use App\Diagnostics\RemoteChecks;
use App\Storage\Vault;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Lock\LockFactory;

/** Require passing local checks before any explicitly requested service or provider probes. */
#[AsCommand(
    name: 'asterism:doctor',
    description: 'Check local deployment health and optionally probe configured endpoints.'
)]
final readonly class DoctorCommand
{
    /** @param \Closure(): RemoteChecks $remote Keep network clients out of offline checks. */
    public function __construct(
        private ValidateCommand $validate,
        private CacheItemPoolInterface $cache,
        #[Autowire(lazy: true)] private LockFactory $locks,
        private Vault $vault,
        #[Autowire(env: 'defined:ASTERISM_VAULT_KEYS')] private bool $keysPresent,
        #[AutowireServiceClosure(RemoteChecks::class)] private \Closure $remote,
    ) {
    }

    /** The default invocation stays offline even with a configured external provider. */
    public function __invoke(
        OutputInterface $output,
        #[Option('Check reachability of a configured service ID with anonymous HEAD')] ?string $connectivity = null,
        #[Option('Probe the configured login provider without signing in a user')] bool $provider = false,
        #[Option('Check a fresh, visible catalog for one service ID without publishing it')] ?string $catalog = null,
        #[Option('Local user ID required for --connectivity and --catalog')] ?string $user = null,
        #[Option('Report format (text or json)')] string $format = 'text',
    ): int {
        $report = new DoctorReport($output, 'json' === $format);
        if (!in_array($format, ['text', 'json'], true)) {
            return $report->finish('Choose a supported format (text or json).');
        }
        $needsUser = null !== $connectivity || null !== $catalog;
        if ($needsUser !== (null !== $user)) {
            return $report->finish('Use --user with --connectivity or --catalog.');
        }

        $config = $this->localChecks($report);
        if ($config) {
            $this->remoteChecks($report, $config, $connectivity, $provider, $catalog, $user);
        } elseif ($provider || $needsUser) {
            $requested = array_filter([
                'connectivity' => null !== $connectivity, 'provider' => $provider, 'catalog' => null !== $catalog,
            ]);
            $report->skip('Remote checks require passing local checks.', ...array_keys($requested));
        }

        return $report->finish();
    }

    /** Report independent local failures together so an operator can fix them in one pass. */
    private function localChecks(DoctorReport $report): ?GatewayConfig
    {
        $config = $this->configuration();
        $report->check('configuration', static fn () => null !== $config);
        $report->check('cache', $this->cacheRoundTrip(...));
        $report->check('locks', $this->exclusiveLock(...));
        if ($this->keysPresent) {
            $report->check('vault', $this->vaultRoundTrip(...));
        } else {
            $report->skip('Vault. ASTERISM_VAULT_KEYS is unset.', 'vault');
        }

        return $report->passed() ? $config : null;
    }

    /** Resolve probe targets from the same configuration that passed validation. */
    private function remoteChecks(
        DoctorReport $report,
        GatewayConfig $config,
        ?string $connectivity,
        bool $provider,
        ?string $catalog,
        ?string $user,
    ): void {
        if (null !== $connectivity) {
            $report->check('connectivity', fn () => ($this->remote)()->connectivity($config, $connectivity, $user));
        }
        if ($provider) {
            $report->check('provider', fn () => ($this->remote)()->provider($config));
        }
        if (null !== $catalog) {
            $report->check('catalog', fn () => ($this->remote)()->catalog($config, $catalog, $user));
        }
    }

    /** Include validation of local OpenAPI documents. Keep file and service names out of deployment logs. */
    private function configuration(): ?GatewayConfig
    {
        try {
            return $this->validate->validate(new SymfonyStyle(new ArrayInput([]), new NullOutput()));
        } catch (\Throwable) {
            return null;
        }
    }

    /** Check reads as well as writes because a disabled cache may acknowledge a discarded write. */
    private function cacheRoundTrip(): bool
    {
        $key = 'asterism.doctor.' . bin2hex(random_bytes(16));
        try {
            $item = $this->cache->getItem($key)->set($key)->expiresAfter(60);
            $passed = $this->cache->save($item) && $key === $this->cache->getItem($key)->get();
        } finally {
            $deleted = $this->cache->deleteItem($key);
        }

        return $passed && $deleted;
    }

    /** Reuse one probe name so file-based stores do not accumulate a lock file per run. */
    private function exclusiveLock(): bool
    {
        $owner = $this->locks->createLock('asterism.doctor');
        if (!$owner->acquire()) {
            return false;
        }
        try {
            $contender = $this->locks->createLock('asterism.doctor');
            if (!$contender->acquire()) {
                return true;
            }
            $contender->release();

            return false;
        } finally {
            $owner->release();
        }
    }

    /** Consume a unique encrypted record immediately. An interrupted probe expires after one minute. */
    private function vaultRoundTrip(): bool
    {
        $id = bin2hex(random_bytes(16));
        $this->vault->put('doctor', $id, [$id], time() + 60);

        return [$id] === $this->vault->pull('doctor', $id);
    }
}
