<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Access\Decision;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\Operation;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use Psr\Cache\CacheException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Cache complete upstream listings, never a caller's permission decisions.
 *
 * @phpstan-import-type Listing from RemoteTools
 * @phpstan-import-type Snapshot from CatalogSlot
 */
final readonly class Discovery
{
    private const GRACE_SECONDS = 300;

    public function __construct(
        private McpUpstream $remote,
        private OpenApiUpstream $openApi,
        private CacheItemPoolInterface $cache,
        private LockFactory $locks,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, Operation> Reapply the current selector rules on every read. */
    public function operations(
        Connection $service,
        Principal $caller,
        bool $refresh = false,
        bool $dryRun = false,
        ?Deadline $deadline = null,
    ): array {
        return $this->select($service, $this->snapshot($service, $caller, $refresh, $dryRun, $deadline));
    }

    /** @return Listing Fetch unfiltered definitions for authorized operators without changing the catalog. */
    public function inventory(Connection $service, Principal $caller, Deadline $deadline): array
    {
        return $this->snapshot($service, $caller, refresh: true, dryRun: true, deadline: $deadline);
    }

    /**
     * Return diagnostics only for operations visible under the current rules.
     *
     * @return array{tools: array<string, Operation>, unsupported: list<array{name: string, reason: string}>}
     */
    public function inspect(Connection $service, Principal $caller, Decision $default, bool $dryRun): array
    {
        $tools = $this->snapshot($service, $caller, true, $dryRun);
        $unsupported = [];
        foreach ($tools as $tool) {
            if (!isset($tool['error'])) {
                continue;
            }
            foreach ($service->discovery->selectedNames($tool['name']) as $name => $rule) {
                if ($service->policy->decide($caller, $default, $rule)->visible()) {
                    $unsupported[] = ['name' => (string) $name, 'reason' => $tool['error']];
                }
            }
        }

        return ['tools' => $this->select($service, $tools), 'unsupported' => $unsupported];
    }

    /**
     * Review only names outside every selector after the operator has checked service visibility.
     * Keep the cached catalog intact so this review cannot change the next diff or publish new tools.
     *
     * @return array{candidates: list<array{name: string}>, unsupported: list<array{name: string, reason: string}>}
     */
    public function candidates(Connection $service, Principal $caller): array
    {
        $report = ['candidates' => [], 'unsupported' => []];
        foreach ($this->snapshot($service, $caller, refresh: true, dryRun: true) as $tool) {
            $name = $tool['name'];
            if ($service->discovery->selectedNames($name)) {
                continue;
            }
            if (isset($tool['error'])) {
                $report['unsupported'][] = ['name' => $name, 'reason' => $tool['error']];
            } else {
                $report['candidates'][] = ['name' => $name];
            }
        }

        return $report;
    }

    /** @return array<string, Operation> Read the previous listing without initiating a refresh. */
    public function previous(Connection $service, Principal $caller): array
    {
        $slot = new CatalogSlot($service, $caller);
        $snapshot = $slot->read($this->cache->getItem($slot->key)->get(), forDiff: true);

        return $this->select($service, $snapshot['tools'] ?? []);
    }

    /**
     * @param Listing $tools
     * @return array<string, Operation>
     */
    private function select(Connection $service, array $tools): array
    {
        $selected = [];
        foreach ($tools as $tool) {
            $names = $service->discovery->selectedNames($tool['name']);
            if (isset($tool['error'])) {
                continue;
            }
            foreach ($names as $local => $rule) {
                $name = $service->prefix . '_' . $local;
                $binding = $service->discovery->binding((string) $local, $tool['inputSchema']);
                $selected[$name] = new Operation(
                    $name,
                    $service->discovery->description((string) $local, $tool['description']),
                    $binding->schema ?? $tool['inputSchema'],
                    $rule,
                    $tool['name'],
                    $tool['method'] ?? null,
                    $tool['path'] ?? null,
                    $tool['mapping'] ?? null,
                    binding: $binding,
                );
            }
        }

        ksort($selected, SORT_STRING);

        return $selected;
    }

    /**
     * Use a bounded stale snapshot only for automatic reads under the same identity.
     *
     * @return Listing
     */
    private function snapshot(
        Connection $service,
        Principal $caller,
        bool $refresh,
        bool $dryRun,
        ?Deadline $deadline = null,
    ): array {
        $slot = new CatalogSlot($service, $caller);
        $previous = $slot->read($this->cache->getItem($slot->key)->get());
        if (!$refresh && ($dryRun || $slot->matchesInterval($previous)) && $this->fresh($slot, $previous)) {
            return $previous['tools'];
        }

        $lock = $this->locks->createLock($slot->key);
        try {
            if (!$lock->acquire()) {
                throw new ToolFailure('discovery_in_progress', 503, ['retry_after' => 5]);
            }

            return $this->publish($slot, $service, $refresh, $dryRun, $deadline);
        } catch (ToolFailure $error) {
            if (!$refresh && !$error->accessDenied && null !== $previous) {
                $fallback = $slot->read($this->cache->getItem($slot->key)->get());
                if ($this->fresh($slot, $fallback, self::GRACE_SECONDS)) {
                    return $fallback['tools'];
                }
            }
            throw $error;
        } finally {
            if ($lock->isAcquired()) {
                $lock->release();
            }
        }
    }

    /**
     * Recheck age after a failed transfer so the wait cannot extend the grace period.
     *
     * @param Snapshot|null $snapshot
     */
    private function fresh(CatalogSlot $slot, ?array $snapshot, int $grace = 0): bool
    {
        return null !== $snapshot && (0 === $slot->interval
            || $this->clock->now()->getTimestamp() < $snapshot['time'] + $slot->interval + $grace);
    }

    /**
     * Recheck the active version under the lock before replacing or invalidating it.
     *
     * @return Listing
     */
    private function publish(
        CatalogSlot $slot,
        Connection $service,
        bool $refresh,
        bool $dryRun,
        ?Deadline $deadline,
    ): array {
        $item = $this->cache->getItem($slot->key);
        $current = $slot->read($item->get());
        if (
            !$refresh && !$dryRun && !$slot->matchesInterval($current)
            && $this->fresh($slot, $current, self::GRACE_SECONDS)
        ) {
            $this->store($slot, $item, $current['tools'], $current['time']);
        }
        if (!$refresh && $this->fresh($slot, $current)) {
            return $current['tools'];
        }

        try {
            $tools = ($service->openApi ? $this->openApi : $this->remote)->discover($service, $deadline);
            if (null === $service->openApi?->contents) {
                $deadline?->remaining();
            }
        } catch (ToolFailure $error) {
            if (!$dryRun && $error->accessDenied && null !== $current) {
                $this->cache->deleteItem($slot->key);
            }
            throw $error;
        }
        if (!$dryRun) {
            $service->discovery->checkListing($tools);
            $this->store($slot, $item, $tools);
        }

        return $tools;
    }

    /**
     * Keep the original discovery time when changing only the retention period under the publication lock.
     *
     * @param Listing $tools
     */
    private function store(CatalogSlot $slot, CacheItemInterface $item, array $tools, ?int $time = null): void
    {
        $now = $this->clock->now()->getTimestamp();
        $time ??= $now;
        $ttl = $slot->interval ? $time + $slot->interval + self::GRACE_SECONDS - $now : null;
        $item->set($slot->snapshot($tools, $time));
        try {
            $saved = $this->cache->save($item->expiresAfter($ttl));
        } catch (CacheException) {
            $saved = false;
        }
        if (!$saved) {
            throw new ToolFailure('discovery_cache_failure', 503);
        }
    }
}
