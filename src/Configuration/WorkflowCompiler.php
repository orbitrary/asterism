<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Catalog\Connection;
use App\Catalog\Operation;
use App\Gateway\ToolFailure;
use App\Workflow\Mapping;
use App\Workflow\Workflow;

/** Compile static workflow definitions without contacting the upstreams. */
final class WorkflowCompiler
{
    /** Step IDs identify prior results. Reject collisions even in conditional branches. */
    public static function compile(\stdClass $definition): Workflow
    {
        $ids = [];
        foreach ($definition->steps as $step) {
            if (isset($ids[$step->id])) {
                throw new InvalidConfiguration("Duplicate step $step->id in $definition->name.");
            }
            $ids[$step->id] = true;
        }
        Mapping::check($definition);

        return new Workflow($definition->steps, $definition->output ?? null);
    }

    /** @param array<string, Connection> $services Indexed by unique prefix after all files have loaded. */
    public static function checkGraph(array $services): void
    {
        $heights = [];
        foreach ($services as $service) {
            foreach ($service->tools as $tool) {
                if ($tool->workflow) {
                    self::height($tool, $services, [], $heights);
                }
            }
        }
    }

    /**
     * Count nested workflows only. Reuse subtree heights across shared dependencies.
     *
     * @param array<string, Connection> $services
     * @param array<string, true> $path
     * @param array<string, int> $heights
     */
    private static function height(Operation $tool, array $services, array $path, array &$heights): int
    {
        if (isset($path[$tool->name])) {
            throw new InvalidConfiguration("Circular workflow reference to $tool->name.");
        }
        if (isset($heights[$tool->name])) {
            return $heights[$tool->name];
        }
        if (count($path) >= Workflow::MAX_DEPTH) {
            throw new InvalidConfiguration("Workflow depth exceeded at $tool->name.");
        }
        $path[$tool->name] = true;
        $height = 1;
        foreach ($tool->workflow->steps as $step) {
            $target = self::target($services, $step->tool);
            if ($target?->workflow) {
                $height = max($height, 1 + self::height($target, $services, $path, $heights));
            }
        }
        if ($height > Workflow::MAX_DEPTH) {
            throw new InvalidConfiguration("Workflow depth exceeded at $tool->name.");
        }

        return $heights[$tool->name] = $height;
    }

    /**
     * Discovered targets must match the configured selectors. Check actual availability at call time.
     *
     * @param array<string, Connection> $services
     */
    private static function target(array $services, string $name): ?Operation
    {
        [$prefix, $local] = explode('_', $name, 2);
        $service = $services[$prefix] ?? throw new InvalidConfiguration("Unknown workflow target prefix $prefix.");
        if (!$service->discovery) {
            return $service->tools[$name] ?? throw new InvalidConfiguration("Unknown workflow target $name.");
        }

        try {
            if (null === $service->discovery->select($local)) {
                throw new InvalidConfiguration("Workflow target $name is excluded by the configured selectors.");
            }
        } catch (ToolFailure) {
            throw new InvalidConfiguration("Ambiguous selectors for workflow target $name.");
        }

        return null;
    }
}
