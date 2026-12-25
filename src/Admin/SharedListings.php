<?php

declare(strict_types=1);

namespace App\Admin;

use App\Access\Principal;
use App\Catalog\Connection;
use App\Configuration\DefinitionStore;
use App\Configuration\GatewayConfig;
use App\Discovery\CatalogSlot;
use App\Discovery\ListingStore;

/** Attach shared upstream contracts for review. Only editable selectors and rules influence execution. */
final readonly class SharedListings
{
    public function __construct(private ListingStore $store)
    {
    }

    /** Only matching, shared listings are portable. Never consult another account's credentials or catalog. */
    public function attach(\stdClass $definition, GatewayConfig $config): \stdClass
    {
        $tools = new \stdClass();
        foreach ($config->connections as $service) {
            if (null !== $listing = $this->read($service)) {
                $tools->{$service->id} = array_values($listing);
            }
        }
        $export = clone $definition;
        if ((array) $tools) {
            // Convert mapping value objects to portable, non-executable JSON/YAML objects.
            $encoded = DefinitionStore::json($tools);
            $export->catalog = (object) [
                'digest' => hash('sha256', $encoded),
                'tools' => json_decode($encoded, flags: JSON_THROW_ON_ERROR),
            ];
        }

        return $export;
    }

    /** @return array<array-key,array{name:string,...}>|null Only a matching shared snapshot can inform validation. */
    public function read(Connection $service): ?array
    {
        if (!$service->discovery?->shared) {
            return null;
        }
        $slot = new CatalogSlot($service, new Principal('export', 'export', [], 'system'));

        return $slot->read($this->store->read($slot))['tools'] ?? null;
    }

    /** Catch accidental edits to generated data. Never load a route or schema from the review section. */
    public static function detach(\stdClass $document): void
    {
        if (!property_exists($document, 'catalog')) {
            return;
        }
        $catalog = $document->catalog;
        if (
            !($catalog->tools ?? null) instanceof \stdClass
            || array_diff(array_keys((array) $catalog), ['digest', 'tools'])
            || ($catalog->digest ?? null) !== hash('sha256', DefinitionStore::json($catalog->tools))
        ) {
            throw new \DomainException('readonly_catalog');
        }
        unset($document->catalog);
    }
}
