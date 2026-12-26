<?php

declare(strict_types=1);

namespace App\Admin;

use App\Catalog\Connection;
use App\Configuration\ConfigLoader;
use App\Discovery\Discovery;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;

/** Inspect the complete administrative inventory, including hidden, unsupported and unselected names. */
final readonly class Inventory
{
    public function __construct(
        private ConfigLoader $loader,
        private Discovery $discovery,
    ) {
    }

    /** @return array<string,mixed> Discovery is explicit, never a side effect of viewing a list. */
    public function discover(string $id): array
    {
        $config = $this->loader->load();
        $target = $config->connections[$id] ?? throw new \DomainException('invalid_definition');
        if (!$target->discovery) {
            throw new \DomainException('invalid_definition');
        }
        $count = $this->discovery->refresh($target, new Deadline(
            error: 'discovery_timeout',
            seconds: $config->discoveryTimeout,
        ));

        return ['connection' => $id, 'count' => $count];
    }

    /** @return list<array<string,mixed>> Prefix and local name stay separate for editing. */
    public function tools(string $filter = '', string $search = ''): array
    {
        $config = $this->loader->load();
        $rows = [];
        foreach ($config->connections as $service) {
            if ('' !== $filter && $service->id !== $filter) {
                continue;
            }
            foreach ($this->names($service) as $name => $item) {
                $qualified = $service->prefix . '_' . $name;
                if ('' !== $search && false === mb_stripos($qualified . ' ' . $item['description'], $search)) {
                    continue;
                }
                $rows[$qualified] = $item + [
                    'name' => (string) $name, 'prefix' => $service->prefix, 'qualified' => $qualified,
                    'connection' => $service->published ? null : $service->id, 'service' => $service->name,
                    'workflow' => null === $service->server, 'discovered' => null !== $service->discovery,
                ];
            }
        }
        ksort($rows, SORT_NATURAL);

        return array_values($rows);
    }

    /** @return iterable<array-key,array<string,mixed>> Combine declared tools with the last published listing. */
    private function names(Connection $service): iterable
    {
        foreach ($service->tools as $operation) {
            $rule = $operation->policy;
            yield $operation->upstreamName => [
                'permit' => $rule->permit, 'deny' => $rule->deny,
                'parameters' => self::parameters($operation->schema),
                'description' => $operation->description, 'access' => $rule->level(),
            ];
        }
        if (!$options = $service->discovery) {
            return;
        }
        $known = $options->declaredTargets();
        try {
            $listing = $this->discovery->inventory($service);
        } catch (ToolFailure) {
            $listing = [];
        }
        foreach ($listing as $source) {
            $names = $options->selectedNames($source['name']);
            foreach (array_replace([$source['name'] => null], $names) as $name => $rule) {
                unset($known[$name]);
                $schema = $source['inputSchema'] ?? [];
                $binding = $rule && !isset($source['error']) ? $options->binding((string) $name, $schema) : null;
                yield $name => $options->groups((string) $name) + [
                    'parameters' => self::parameters($binding->schema ?? $schema),
                    'description' => $options->description((string) $name, $source['description'] ?? ''),
                    'access' => $rule?->level() ?? 'inherit',
                    'issue' => $source['error'] ?? ($rule ? null : 'unselected'),
                ];
            }
        }
        foreach ($known as $name => $target) {
            yield $name => $options->groups((string) $name) + [
                'description' => $target, 'access' => $options->declared((string) $name)?->level() ?? 'inherit',
                'issue' => 'missing'];
        }
    }

    /**
     * @param array<string,mixed> $schema
     * @return list<string> Workflow choices use the exposed input contract after fixed bindings.
     */
    private static function parameters(array $schema): array
    {
        return array_map('strval', array_keys((array) ($schema['properties'] ?? [])));
    }
}
