<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Access\Decision;

/**
 * One operation and its caller-specific decision for this request.
 *
 * @phpstan-type ToolDescription array{
 *     service: string, name: string, description: string, access: value-of<Decision>, reason?: string,
 *     required?: list<string>, parameters?: list<array-key>, inputSchema?: array<string, mixed>
 * }
 */
final readonly class Entry
{
    public function __construct(public Connection $service, public Operation $operation, public Decision $access)
    {
    }

    /** @return ToolDescription Expose public metadata without the execution target. */
    public function describe(string $detail = 'full'): array
    {
        $tool = $this->operation;
        $data = [
            'service' => $this->service->id,
            'name' => $tool->name,
            'description' => $tool->description,
            'access' => $this->access->value,
        ];
        if ($reason = $this->access->reason()) {
            $data['reason'] = $reason;
        }
        if ('summary' === $detail) {
            $data['required'] = $tool->schema['required'] ?? [];
            $data['parameters'] = array_keys((array) ($tool->schema['properties'] ?? []));
        } elseif ('full' === $detail) {
            $data['inputSchema'] = $tool->schema;
        }

        return $data;
    }
}
