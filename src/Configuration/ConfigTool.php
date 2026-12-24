<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Access\Policy;
use App\Catalog\Catalog;
use App\Discovery\Discovery;
use App\Gateway\ToolFailure;

/** Keep the operator's unresolved snapshot private. Only the inventory may contact configured services. */
final readonly class ConfigTool
{
    public function __construct(public Policy $policy, private \stdClass $profile)
    {
    }

    /**
     * @param array<string, mixed> $args Validated by the shared gateway definition.
     * @return array<string, mixed>
     */
    public function run(GatewayConfig $config, Catalog $catalog, Discovery $discovery, array $args): array
    {
        $allowed = match ($args['action']) {
            'inventory' => ['service', 'detail', 'search', 'offset', 'limit'],
            'generate' => ['service', 'kind', 'definition'],
            'schema' => [],
            default => throw new ToolFailure('invalid_arguments'),
        };
        if (array_diff(array_keys($args), ['action', ...$allowed])) {
            throw new ToolFailure('invalid_arguments');
        }
        if ('inventory' === $args['action']) {
            return ConfigInventory::page($config, $catalog, $discovery, $args);
        }
        if ('schema' === $args['action']) {
            return ['schema' => json_decode(YamlDocument::schema(), flags: JSON_THROW_ON_ERROR)];
        }
        if (!isset($args['kind'], $args['definition'])) {
            throw new ToolFailure('invalid_arguments');
        }

        return ConfigDraft::generate(
            $args['kind'],
            $args['definition'],
            $args['service'] ?? null,
            $this->profile,
            $config
        );
    }
}
