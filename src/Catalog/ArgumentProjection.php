<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Gateway\ToolFailure;
use Opis\JsonSchema\CompliantValidator;

/** Derive a closed caller schema from declared upstream fields, literal values and allowed paths. */
final class ArgumentProjection
{
    private readonly CompliantValidator $validator;

    public function __construct()
    {
        $this->validator = new CompliantValidator();
    }

    /**
     * Compile the approved object paths into a tree. A leaf cannot also be a parent.
     *
     * @param list<string> $expose Paths contain only schema property names, including literal dots.
     */
    public function project(\stdClass $schema, \stdClass $fixed, array $expose): \stdClass
    {
        $tree = new \stdClass();
        foreach ($expose as $path) {
            $node = $tree;
            $parts = explode('/', substr($path, 1));
            $leaf = array_pop($parts);
            foreach ($parts as $part) {
                $node->$part ??= new \stdClass();
                if (!$node->$part instanceof \stdClass) {
                    throw new ToolFailure('invalid_argument_binding', 503);
                }
                $node = $node->$part;
            }
            if (isset($node->$leaf)) {
                throw new ToolFailure('invalid_argument_binding', 503);
            }
            $node->$leaf = true;
        }

        return $this->narrow($schema, $fixed, $tree);
    }

    /** Every required field must either be supplied by configuration or reachable by the caller. */
    private function narrow(\stdClass $schema, \stdClass $fixed, \stdClass $tree): \stdClass
    {
        $names = array_keys((array) $tree + (array) $fixed);
        if (
            'object' !== $schema->type || array_diff($schema->required ?? [], $names)
            || array_diff($names, array_keys((array) ($schema->properties ?? [])))
        ) {
            throw new ToolFailure('invalid_argument_binding', 503);
        }

        $public = clone $schema;
        $public->properties = new \stdClass();
        $public->additionalProperties = false;
        unset($public->required);
        foreach ($names as $key) {
            $name = (string) $key;
            $field = $schema->properties->$name;
            if (!isset($tree->$name)) {
                $this->literal($field, $fixed->$name);
                continue;
            }

            $child = $this->field($field, $fixed, $name, $tree->$name);
            $public->properties->$name = $child;
            if ($this->required($schema, $name, $fixed, $child)) {
                $public->required[] = $name;
            }
        }
        $this->bounds($public, $fixed);

        return $public;
    }

    /** Detect misspelled keys in fully fixed objects, even when the upstream accepts additional properties. */
    private function literal(\stdClass $field, mixed $value): void
    {
        if ($value instanceof \stdClass) {
            $this->narrow($field, $value, new \stdClass());
        } elseif (!$this->validator->validate($value, $field)->isValid()) {
            throw new ToolFailure('invalid_argument_binding', 503);
        }
    }

    /** Expose individual scalar fields or complete scalar arrays. Never open an entire object subtree. */
    private function field(\stdClass $field, \stdClass $fixed, string $name, bool|\stdClass $allowed): \stdClass
    {
        $bound = property_exists($fixed, $name);
        if (true === $allowed) {
            $type = 'array' === $field->type ? $field->items->type : $field->type;
            if ($bound || in_array($type, ['object', 'array'], true)) {
                throw new ToolFailure('invalid_argument_binding', 503);
            }

            return $field;
        }
        if ($bound && !$fixed->$name instanceof \stdClass) {
            throw new ToolFailure('invalid_argument_binding', 503);
        }

        return $this->narrow($field, $fixed->$name ?? new \stdClass(), $allowed);
    }

    /** A fixed subtree ensures its parent exists, even when the caller omits all its optional inputs. */
    private function required(\stdClass $schema, string $name, \stdClass $fixed, \stdClass $child): bool
    {
        return property_exists($fixed, $name)
            ? isset($child->required) || ($child->minProperties ?? 0) > 0
            : in_array($name, $schema->required ?? [], true);
    }

    /** Adjust object counts for invisible fields. Reject conditional counts the public schema cannot express. */
    private function bounds(\stdClass $public, \stdClass $fixed): void
    {
        $fields = (array) $public->properties;
        $shared = array_intersect_key((array) $fixed, $fields);
        $hidden = count((array) $fixed) - count($shared);
        $minimum = max(0, ($public->minProperties ?? 0) - $hidden);
        $maximum = ($public->maxProperties ?? PHP_INT_MAX) - $hidden;
        $required = $public->required ?? [];
        if (
            $minimum > count($fields) || $maximum < count($required)
            || ($shared && array_diff(array_keys($shared), $required)
                && ($minimum > count($shared) || $maximum < count($fields)))
        ) {
            throw new ToolFailure('invalid_argument_binding', 503);
        }
        if (isset($public->minProperties)) {
            $public->minProperties = $minimum <= count($shared) ? 0 : $minimum;
        }
        if (isset($public->maxProperties)) {
            $public->maxProperties = $maximum;
        }
    }
}
