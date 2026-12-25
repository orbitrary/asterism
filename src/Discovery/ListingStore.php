<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Catalog\HttpMapping;
use App\Storage\Database;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Durable manual discovery. Never unserialize classes or mix a private listing with a shared one.
 *
 * @phpstan-import-type Snapshot from CatalogSlot
 */
final readonly class ListingStore
{
    public function __construct(private Database $db, private ?EventDispatcherInterface $events = null)
    {
    }

    /** @param Snapshot $snapshot */
    public function save(CatalogSlot $slot, array $snapshot): void
    {
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $this->db->transaction(function () use ($slot, $json) {
            $this->db->put($slot->key, $json);
            if ($slot->shared) {
                $this->events?->dispatch($slot);
            }
        });
    }

    /** @return Snapshot|null Restore only the value objects created by the OpenAPI importer. */
    public function read(CatalogSlot $slot): ?array
    {
        $json = $this->db->get($slot->key);
        if (null === $json) {
            return null;
        }
        $snapshot = (array) json_decode($json, flags: JSON_THROW_ON_ERROR);
        $tools = [];
        foreach ($snapshot['tools'] as $name => $item) {
            if (isset($item->inputSchema)) {
                $item->inputSchema = (array) $item->inputSchema;
            }
            if (isset($item->mapping)) {
                $map = $item->mapping;
                $item->mapping = new HttpMapping(
                    $map->pathParameters,
                    $map->queryParameters,
                    $map->hasBody,
                    (array) $map->queryArrays,
                );
            }
            $tools[$name] = (array) $item;
        }
        $snapshot['tools'] = $tools;

        return $snapshot;
    }

    /** Remove a listing after an explicit upstream authorization refusal. */
    public function forget(CatalogSlot $slot): void
    {
        $this->db->put($slot->key, null);
    }
}
