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
    public function __construct(
        private McpUpstream $remote,
        private OpenApiUpstream $openApi,
        private CacheItemPoolInterface $cache,
        private LockFactory $locks,
        private ClockInterface $clock,
        private ?ListingStore $store = null,
    ) {
    }

    /** @return array<string, Operation> Reapply the current selector rules on every read. */
    public function operations(
        Connection $service,
        bool $refresh = false,
        bool $dryRun = false,
        ?Deadline $deadline = null,
    ): array {
        return $this->select($service, $this->snapshot($service, $refresh, $dryRun, $deadline));
    }

    /** Publish the full inventory before applying selectors or account permissions. */
    public function refresh(Connection $service, Deadline $deadline): int
    {
        return count($this->snapshot($service, refresh: true, dryRun: false, deadline: $deadline));
    }

    /** @return Listing Read unfiltered definitions for authorized operators without changing the catalog. */
    public function inventory(Connection $service): array
    {
        return $this->snapshot($service, refresh: false, dryRun: true);
    }

    /**
     * Return diagnostics only for operations visible under the current rules.
     *
     * @return array{tools: array<string, Operation>, unsupported: list<array{name: string, reason: string}>}
     */
    public function inspect(Connection $service, Principal $caller, Decision $default, bool $dryRun): array
    {
        $tools = $this->snapshot($service, true, $dryRun);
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
    public function candidates(Connection $service): array
    {
        $report = ['candidates' => [], 'unsupported' => []];
        foreach ($this->snapshot($service, refresh: true, dryRun: true) as $tool) {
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
    public function previous(Connection $service): array
    {
        $slot = new CatalogSlot($service);
        $snapshot = $slot->read($this->read($slot), forDiff: true);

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

    /** @return Snapshot|null The fallback cache is used by standalone service consumers. */
    private function read(CatalogSlot $slot): ?array
    {
        return $this->store ? $this->store->read($slot) : $this->cache->getItem($slot->key)->get();
    }

    /** @return Listing Clients can only read the last successful, matching manual discovery. */
    private function snapshot(
        Connection $service,
        bool $refresh,
        bool $dryRun,
        ?Deadline $deadline = null,
    ): array {
        $slot = new CatalogSlot($service);
        if (!$refresh) {
            $saved = $slot->read($this->read($slot));
            if (!$saved) {
                throw new ToolFailure('discovery_required', 503);
            }
            $service->discovery->checkListing($saved['tools']);

            return $saved['tools'];
        }
        $lock = $this->locks->createLock($slot->key);
        if (!$lock->acquire()) {
            throw new ToolFailure('discovery_in_progress', 503, ['retry_after' => 5]);
        }
        try {
            $tools = ($service->openApi ? $this->openApi : $this->remote)->discover($service, $deadline);
            if (null === $service->openApi?->contents) {
                $deadline?->remaining();
            }
            if (!$dryRun) {
                $service->discovery->checkListing($tools);
                $this->publish($slot, $tools);
            }

            return $tools;
        } catch (ToolFailure $error) {
            if (!$dryRun && $error->accessDenied && $slot->read($this->read($slot), forDiff: true)) {
                if ($this->store) {
                    $this->store->forget($slot);
                } else {
                    $this->cache->deleteItem($slot->key);
                }
            }
            // Only a tool call can ask the caller for personal credentials.
            if ($error->credentialAction()) {
                throw new ToolFailure('discovery_access_denied', 503, accessDenied: true);
            }
            throw $error;
        } finally {
            $lock->release();
        }
    }

    /** @param Listing $tools Replace only a complete, validated listing. */
    private function publish(CatalogSlot $slot, array $tools): void
    {
        $snapshot = $slot->snapshot($tools, $this->clock->now()->getTimestamp());
        if ($this->store) {
            $this->store->save($slot, $snapshot);

            return;
        }
        $item = $this->cache->getItem($slot->key);
        try {
            $saved = $this->cache->save($item->set($snapshot)->expiresAfter(null));
        } catch (CacheException) {
            $saved = false;
        }
        if (!$saved) {
            throw new ToolFailure('discovery_cache_failure', 503);
        }
    }
}
