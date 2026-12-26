<?php

declare(strict_types=1);

namespace App\Admin;

use App\Catalog\DiscoveryOptions;

/** Edit access and group requirements in place without changing which other operations are selected. */
final class SelectorEditor
{
    /** An exact selector can be edited directly. Never narrow a wildcard by creating a new selector. */
    public static function discovered(\stdClass $parent, \stdClass $input): void
    {
        $name = $input->name;
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}\z/', $name)) {
            throw new \DomainException('invalid_definition');
        }
        $rule = DiscoveryOptions::fromConfig($parent)->select($name);
        if (!$rule && true !== ($input->select ?? false)) {
            throw new \DomainException('unselected');
        }
        $tool = self::selector($parent, $name, null === $rule);
        if ($tool) {
            if (isset($parent->discovery->access->$name)) {
                // A legacy access override had replaced the selector's fallback and forced state.
                unset($parent->discovery->access->$name, $tool->policy, $tool->state);
            }
            self::rules($tool, $input);

            return;
        }
        $options = $parent->discovery ??= new \stdClass();
        if ('inherit' === $input->access && isset($options->access->$name)) {
            unset($options->access->$name);
        } elseif ('inherit' !== $input->access && $rule?->level() !== $input->access) {
            $options->access ??= new \stdClass();
            $options->access->$name = $input->access;
        }
        if (isset($input->permit) || isset($input->deny)) {
            self::override($options, $name, $input);
        }
    }

    /** Carry existing per-name groups into a new selector only on explicit inclusion. */
    private static function selector(\stdClass $parent, string $name, bool $include): ?\stdClass
    {
        if ($include) {
            $tool = $parent->discovery->groups->$name ?? new \stdClass();
            if (isset($parent->discovery->groups->$name)) {
                unset($parent->discovery->groups->$name);
            }
            $tool->name = $name;
            $parent->tools[] = $tool;

            return $tool;
        }
        foreach ($parent->tools ?? [] as $tool) {
            if (($tool->name ?? $tool->match) === $name) {
                return $tool;
            }
        }

        return null;
    }

    /** Keep group overrides independent of access overrides, including an explicit return to inheritance. */
    private static function override(\stdClass $options, string $name, \stdClass $input): void
    {
        $options->groups ??= new \stdClass();
        $groups = $options->groups->$name ??= new \stdClass();
        self::groups($groups, $input);
        if (!(array) $groups) {
            unset($options->groups->$name);
        }
        if (!(array) $options->groups) {
            unset($options->groups);
        }
    }

    /** A group-only change must retain the original fallback and forced state. */
    public static function rules(\stdClass $node, \stdClass $input): void
    {
        self::groups($node, $input);
        if (($node->access ?? $node->state ?? $node->policy ?? 'inherit') === $input->access) {
            return;
        }
        unset($node->policy, $node->state, $node->access);
        if ('inherit' !== $input->access) {
            $node->access = $input->access;
        }
    }

    /** An empty list clears just that requirement. The schema validates nonempty lists before commit. */
    private static function groups(\stdClass $node, \stdClass $input): void
    {
        foreach (['permit', 'deny'] as $field) {
            if (isset($input->$field)) {
                if ([] === $input->$field) {
                    unset($node->$field);
                } else {
                    $node->$field = $input->$field;
                }
            }
        }
    }
}
