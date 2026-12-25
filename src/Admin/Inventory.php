<?php

declare(strict_types=1);

namespace App\Admin;

use App\Access\Principal;
use App\Catalog\Connection;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Credentials\Resolver;
use App\Discovery\Discovery;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;

/** Inspect the complete administrative inventory, including hidden, unsupported and unselected names. */
final readonly class Inventory
{
    public function __construct(
        private ConfigLoader $loader,
        private Resolver $resolver,
        private Discovery $discovery,
    ) {
    }

    /** @return array<string,mixed> Discovery is explicit, never a side effect of viewing a list. */
    public function discover(string $id, Principal $principal): array
    {
        $config = $this->loader->load();
        $target = $config->connections[$id] ?? throw new \DomainException('invalid_definition');
        if (!$target->discovery) {
            throw new \DomainException('invalid_definition');
        }
        $target = $this->target($target, $principal, $config);
        $tools = $this->discovery->operations($target, $principal, true, deadline: new Deadline(
            error: 'discovery_timeout',
            seconds: $config->discoveryTimeout,
        ));

        return ['connection' => $id, 'count' => count($tools)];
    }

    /** @return list<array<string,mixed>> Prefix and local name stay separate for editing. */
    public function tools(Principal $principal, string $filter = '', string $search = ''): array
    {
        $config = $this->loader->load();
        $rows = [];
        foreach ($config->connections as $service) {
            if ('' !== $filter && $service->id !== $filter) {
                continue;
            }
            foreach ($this->names($service, $principal, $config) as $name => $item) {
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

    /** @return iterable<array-key,array<string,mixed>> Read only the operator's own or a shared listing. */
    private function names(Connection $service, Principal $caller, GatewayConfig $config): iterable
    {
        foreach ($service->tools as $operation) {
            $rule = $operation->policy;
            yield $operation->upstreamName => [
                'parameters' => self::parameters($operation->schema),
                'description' => $operation->description, 'access' => $rule->access->value ?? $rule->state()
                    ?? $rule->fallback->value ?? 'inherit',
            ];
        }
        if (!$options = $service->discovery) {
            return;
        }
        $known = $options->declaredTargets();
        try {
            $listing = $this->discovery->inventory(
                $this->target($service, $caller, $config),
                $caller,
                new Deadline(error: 'discovery_timeout')
            );
        } catch (ToolFailure) {
            $listing = [];
        }
        foreach ($listing as $source) {
            $names = $options->selectedNames($source['name']);
            foreach (array_replace([$source['name'] => null], $names) as $name => $rule) {
                unset($known[$name]);
                $schema = $source['inputSchema'] ?? [];
                $binding = $rule && !isset($source['error']) ? $options->binding((string) $name, $schema) : null;
                yield $name => [
                    'parameters' => self::parameters($binding->schema ?? $schema),
                    'description' => $options->description((string) $name, $source['description'] ?? ''),
                    'access' => $rule->access->value ?? $rule?->state() ?? $rule->fallback->value ?? 'inherit',
                    'issue' => $source['error'] ?? ($rule ? null : 'unselected'),
                ];
            }
        }
        foreach ($known as $name => $target) {
            yield $name => ['description' => $target, 'access' => $options->levels[$name] ?? 'inherit',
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

    /** Local specifications do not require a credential, even on authenticated execution targets. */
    private function target(Connection $service, Principal $caller, GatewayConfig $config): Connection
    {
        return $service->auth && null === $service->openApi?->contents
            ? $this->resolver->resolve($service, $caller, $config->security) : $service;
    }
}
