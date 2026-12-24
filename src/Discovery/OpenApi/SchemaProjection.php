<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Gateway\ToolFailure;

/** Project OpenAPI input constraints into the shared gateway vocabulary. */
final class SchemaProjection
{
    /** Never extend a closed branch or discard a competing constraint while flattening allOf. */
    public static function intersect(\stdClass $target, \stdClass $branch): void
    {
        if (
            (false === ($target->additionalProperties ?? true) && isset($branch->properties))
            || (false === ($branch->additionalProperties ?? true) && isset($target->properties))
        ) {
            throw new ToolFailure('unsupported_upstream_schema', 503);
        }
        foreach (get_object_vars($branch) as $keyword => $value) {
            if (!property_exists($target, (string) $keyword)) {
                $target->$keyword = $value;
            } elseif ('properties' === $keyword && !array_intersect_key((array) $target->properties, (array) $value)) {
                $target->properties = (object) ((array) $target->properties + (array) $value);
            } elseif ('required' === $keyword && is_array($target->required) && is_array($value)) {
                $target->required = [...$target->required, ...$value];
            } elseif ($value !== $target->$keyword) {
                throw new ToolFailure('unsupported_upstream_schema', 503);
            }
        }
    }

    /** Opis compares numeric bounds as doubles. Keep int64 inside the exact JSON integer range. */
    public static function integerBounds(\stdClass $schema): void
    {
        if ('integer' !== ($schema->type ?? null) || !in_array($schema->format ?? null, ['int32', 'int64'], true)) {
            return;
        }
        foreach (['minimum', 'maximum'] as $name) {
            if (property_exists($schema, $name) && !is_int($schema->$name)) {
                throw new ToolFailure('unsupported_upstream_schema', 503);
            }
        }
        [$min, $max] = 'int32' === $schema->format ? [-2147483648, 2147483647] : [-9007199254740991, 9007199254740991];
        $schema->minimum = max($min, $schema->minimum ?? $min);
        $schema->maximum = min($max, $schema->maximum ?? $max);
        unset($schema->format);
    }
}
