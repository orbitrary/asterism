<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Access\Principal;
use App\Catalog\Connection;

/**
 * Keep one replaceable listing per service and owner.
 *
 * @phpstan-import-type Listing from RemoteTools
 * @phpstan-type Snapshot array{version: string, source: string|null, time: int, tools: Listing}
 */
final readonly class CatalogSlot
{
    public string $key;
    public bool $shared;
    private string $version;
    private ?string $revision;

    /** Serialize competing refreshes under the same lock, but never reuse a different identity. */
    public function __construct(Connection $service, Principal $caller)
    {
        $shared = $this->shared = $service->discovery->shared;
        $owner = $shared ? null : $caller->key();
        $this->key = 'asterism.listing.' . hash('sha256', serialize([$service->id, $owner]));
        $this->version = hash('sha256', serialize([$service->version(), $shared ? null : $caller->groups]));
        $this->revision = $service->openApi?->revision;
    }

    /**
     * Only an explicit diff may inspect an older file revision under the same credentials and groups.
     *
     * @param Snapshot|null $snapshot
     * @return Snapshot|null
     */
    public function read(?array $snapshot, bool $forDiff = false): ?array
    {
        if (
            ($snapshot['version'] ?? null) !== $this->version
            || (!$forDiff && $snapshot['source'] !== $this->revision)
        ) {
            return null;
        }

        return $snapshot;
    }

    /**
     * Store only fingerprints and validated upstream data. Permissions are evaluated on each read.
     *
     * @param Listing $tools
     * @return Snapshot
     */
    public function snapshot(array $tools, int $time): array
    {
        return [
            'version' => $this->version, 'source' => $this->revision,
            'time' => $time, 'tools' => $tools,
        ];
    }
}
