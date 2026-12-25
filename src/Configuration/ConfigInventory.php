<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Access\Policy;
use App\Catalog\Catalog;
use App\Catalog\Connection;
use App\Discovery\Discovery;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;

/**
 * Read-only inventory for authorized configuration authors. No entry grants execution rights.
 *
 * @phpstan-type Options array{
 *     service?: string, search?: string, offset?: int|float, limit?: int|float, detail?: string
 * }
 * @phpstan-type Item array{name: string, access: string, ...<string, mixed>}
 * @phpstan-type Source array{
 *     name: string, description?: string, inputSchema?: array<string, mixed>, error?: string, ...
 * }
 */
final class ConfigInventory
{
    /**
     * Page one service at a time. Listing services needs no credentials or upstream contact.
     *
     * @param Options $args
     * @return array{total: int, items: list<Item>, policy?: string}
     */
    public static function page(GatewayConfig $config, Catalog $catalog, Discovery $discovery, array $args): array
    {
        $service = isset($args['service'])
            ? $config->connections[$args['service']] ?? throw new ToolFailure('unknown_service', 404)
            : null;
        $full = 'full' === ($args['detail'] ?? 'compact');
        $rows = $service
            ? self::tools($config, $catalog, $discovery, $service)
            : self::services($config, $catalog);
        $items = [];
        $total = 0;
        foreach ($rows as $item) {
            if (isset($args['search']) && !self::matches($item, $args['search'])) {
                continue;
            }
            if ($total++ < ($args['offset'] ?? 0) || count($items) >= ($args['limit'] ?? 25)) {
                continue;
            }
            if (!$full) {
                unset($item['rules'], $item['expose'], $item['inputSchema']);
            }
            $items[] = $item;
        }

        return ['total' => $total, 'items' => $items] + ($full ? ['policy' => $config->default->value] : []);
    }

    /** @param Item $item Match either form of the name without searching schemas or group data. */
    private static function matches(array $item, string $search): bool
    {
        foreach (['name', 'qualified', 'alias_of', 'description', 'id', 'prefix'] as $field) {
            if (isset($item[$field]) && false !== mb_stripos($item[$field], $search)) {
                return true;
            }
        }

        return false;
    }

    /** @return iterable<Item> Service-level policy and ordinary visibility can differ due to tool rules. */
    private static function services(GatewayConfig $config, Catalog $catalog): iterable
    {
        foreach ($config->connections as $service) {
            yield [
                'id' => $service->id,
                'name' => $service->name,
                'prefix' => $service->prefix,
                'type' => match (true) {
                    $service->published => 'published',
                    null === $service->server => 'virtual',
                    null !== $service->openApi => 'openapi',
                    null !== $service->discovery => 'mcp',
                    default => 'http',
                },
                'visible' => isset($catalog->services[$service->id]),
                'access' => $service->policy->decide($catalog->caller, $config->default)->value,
                'rules' => self::rules($service->policy),
            ];
        }
    }

    /** @return iterable<Item> Include unsupported and missing names with no executable mapping. */
    private static function tools(
        GatewayConfig $config,
        Catalog $catalog,
        Discovery $discovery,
        Connection $service,
    ): iterable {
        $deadline = new Deadline(error: 'discovery_timeout', seconds: $config->discoveryTimeout);
        foreach (self::sources($catalog, $discovery, $service, $deadline) as [$name, $rule, $source]) {
            $item = ['name' => $name, 'qualified' => $service->prefix . '_' . $name];
            if ($rule) {
                $item['rules'] = self::rules($rule);
            }
            if ($name !== $source['name']) {
                $item['alias_of'] = $source['name'];
                $item['description'] = $service->discovery->description($name, '');
            }
            if (isset($source['error'])) {
                yield $item + ['access' => 'unsupported', 'reason' => $source['error']];
            } elseif (!isset($source['inputSchema'])) {
                yield $item + ['access' => 'missing'];
            } else {
                $access = $rule ? $service->policy->decide($catalog->caller, $config->default, $rule)->value
                    : 'unselected';
                $contract = self::contract($service, $name, $source['inputSchema'], isset($item['alias_of']));
                yield $item + $contract + [
                    'description' => $source['description'], 'access' => $access,
                ];
            }
        }
    }

    /** @return iterable<array{string, ?Policy, Source}> Use the caller's effective credentials only for remote data. */
    private static function sources(
        Catalog $catalog,
        Discovery $discovery,
        Connection $service,
        Deadline $deadline,
    ): iterable {
        foreach ($service->tools as $tool) {
            yield [$tool->upstreamName, $tool->policy, [
                'name' => $tool->upstreamName, 'description' => $tool->description, 'inputSchema' => $tool->schema,
            ]];
        }
        if (!$options = $service->discovery) {
            return;
        }

        $target = null === $service->openApi?->contents ? $catalog->target($service, $deadline) : $service;
        $listing = $discovery->inventory($target, $catalog->caller, $deadline);
        foreach ($listing as $source) {
            $name = $source['name'];
            $selected = $options->selectedNames($name);
            foreach (array_replace([$name => null], $selected) as $local => $rule) {
                yield [(string) $local, $rule, $source];
            }
        }
        foreach ($options->declaredTargets() as $local => $upstream) {
            if (!isset($listing[$upstream])) {
                yield [(string) $local, $options->declared((string) $local), ['name' => $upstream]];
            }
        }
    }

    /**
     * Use the source contract for authoring and the projected contract for an alias.
     *
     * @param array<string, mixed> $schema
     * @return array{inputSchema?: array<string, mixed>, expose?: list<string>, access?: string, reason?: string}
     */
    private static function contract(Connection $service, string $name, array $schema, bool $alias): array
    {
        try {
            $binding = $service->discovery?->binding($name, $schema);
        } catch (ToolFailure $error) {
            return ['access' => 'unsupported', 'reason' => $error->getMessage()];
        }

        if (!$binding) {
            return ['inputSchema' => $schema];
        }

        return ['inputSchema' => $alias ? $binding->schema : $schema, 'expose' => $binding->expose];
    }

    /** @return array{policy: string, permit: list<string>, deny: list<string>, state?: string, access?: string} */
    private static function rules(Policy $policy): array
    {
        return [
            'policy' => $policy->fallback->value ?? 'inherit',
            'permit' => $policy->permit,
            'deny' => $policy->deny,
        ] + ($policy->state() ? ['state' => $policy->state()] : [])
            + ($policy->access ? ['access' => $policy->access->value] : []);
    }
}
