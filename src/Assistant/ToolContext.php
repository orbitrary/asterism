<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Access\Decision;
use App\Catalog\Catalog;
use App\Catalog\Entry;
use App\Gateway\Deadline;

/**
 * Project the same approved metadata for full catalogs and optional local searches.
 *
 * @phpstan-type Candidate Entry|array{name: string, access: 'deny', description: string, reason: string}
 * @phpstan-type Contract array{
 *     name: string, access: value-of<Decision>, description: string,
 *     inputSchema?: array<string, mixed>, reason?: string
 * }
 */
final class ToolContext
{
    /** @return iterable<Candidate> Resolve discovery before reading its approved denial notices. */
    public static function candidates(Catalog $catalog, Deadline $deadline): iterable
    {
        yield from $catalog->entries(deadline: $deadline);
        foreach ($catalog->assistant->denied() as $name => $summary) {
            yield [
                'name' => $name, 'access' => Decision::Deny->value, 'description' => $summary,
                'reason' => 'You do not have permission to use this tool.',
            ];
        }
    }

    /**
     * Copy only public fields. A workflow's steps, execution mapping and connection are private.
     *
     * @return Contract
     */
    public static function contract(Entry $entry): array
    {
        $tool = $entry->operation;
        $data = [
            'name' => $tool->name, 'access' => $entry->access->value, 'description' => $tool->description,
            'inputSchema' => self::schema($tool->schema),
        ];
        if ($reason = $entry->access->reason()) {
            $data['reason'] = $reason;
        }

        return $data;
    }

    /**
     * InputContract validates the public schema vocabulary. Omit example values in defaults at every depth.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function schema(array $schema): array
    {
        unset($schema['default']);
        if (isset($schema['properties'])) {
            $fields = [];
            foreach ($schema['properties'] as $name => $field) {
                $fields[$name] = self::schema((array) $field);
            }
            $schema['properties'] = (object) $fields;
        }
        if (isset($schema['items'])) {
            $schema['items'] = self::schema((array) $schema['items']);
        }

        return $schema;
    }
}
