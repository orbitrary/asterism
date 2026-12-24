<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Configuration\InvalidConfiguration;
use App\Gateway\ToolFailure;

/**
 * Substitute whole JSON values. Never interpolate strings or interpret the substituted data again.
 *
 * @phpstan-type Context array<string, \stdClass|array{result: mixed}>
 */
final class Mapping
{
    private const MAX_DEPTH = 16;
    private const MAX_ARGUMENT_BYTES = 262_144;
    private const MAX_OUTPUT_BYTES = 1_048_576;
    private int $bytes = 0;

    /** Check reference order, declared input fields and paths before any side effects. */
    public static function check(\stdClass $definition): void
    {
        $known = [];
        foreach ($definition->steps as $step) {
            if (isset($step->when)) {
                if (!is_string($step->when->value) || !str_starts_with($step->when->value, '{')) {
                    throw new InvalidConfiguration("Expected a reference in $definition->name at $step->id.");
                }
                self::inspect($definition, $step->when->value, $known);
            }
            self::inspect($definition, $step->arguments ?? null, $known);
            $known[$step->id] = true;
        }
        self::inspect($definition, $definition->output ?? null, $known);
    }

    /**
     * Validate templates once. Runtime results can have arbitrary JSON shapes.
     *
     * @param array<string, true> $known IDs of earlier steps.
     */
    private static function inspect(\stdClass $definition, mixed $value, array $known, int $depth = 0): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidConfiguration("Mapping too deep in $definition->name.");
        }
        if (is_array($value) || $value instanceof \stdClass) {
            foreach ($value as $item) {
                self::inspect($definition, $item, $known, $depth + 1);
            }

            return;
        }
        if (!is_string($value) || !strpbrk($value, '{}')) {
            return;
        }
        if (!preg_match('/\A\{([a-zA-Z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_-]+)*)\}\z/', $value, $matches)) {
            throw new InvalidConfiguration("Invalid reference in $definition->name.");
        }
        $parts = explode('.', $matches[1]);
        if ('input' === $parts[0]) {
            self::checkInput($definition, array_slice($parts, 1));
        } elseif (!isset($known[$parts[0]]) || 'result' !== ($parts[1] ?? null)) {
            throw new InvalidConfiguration("Unknown or forward step reference in $definition->name.");
        }
    }

    /**
     * Reject paths that cannot occur given the workflow's declared input contract.
     *
     * @param list<string> $path
     */
    private static function checkInput(\stdClass $definition, array $path): void
    {
        $schema = $definition->inputSchema ?? null;
        foreach ($path as $part) {
            if ('array' === ($schema->type ?? null) && ctype_digit($part)) {
                $schema = $schema->items;
            } elseif ('object' === ($schema->type ?? null) && isset($schema->properties->$part)) {
                $schema = $schema->properties->$part;
            } elseif ('object' === ($schema->type ?? null) && ($schema->additionalProperties ?? true)) {
                break;
            } else {
                throw new InvalidConfiguration("Unknown input reference in $definition->name.");
            }
        }
    }

    /**
     * A missing value is distinct from an explicitly provided null.
     *
     * @param Context $context
     */
    public static function matches(\stdClass $condition, array $context): bool
    {
        try {
            return self::lookup($condition->value, $context) === $condition->equals;
        } catch (ToolFailure) {
            return false;
        }
    }

    /**
     * Bound repeated references before materializing the full expanded payload.
     *
     * @param Context $context
     */
    public function resolve(mixed $template, array $context, bool $output = false): mixed
    {
        $this->bytes = 0;
        $limit = $output ? self::MAX_OUTPUT_BYTES : self::MAX_ARGUMENT_BYTES;
        $result = $this->replace($template, $context, $limit);
        self::encode($result, $limit);

        return $result;
    }

    /**
     * Copy template containers without modifying configuration or interpreting upstream values.
     *
     * @param Context $context
     */
    private function replace(mixed $value, array $context, int $limit): mixed
    {
        if (is_string($value) && str_starts_with($value, '{')) {
            $result = self::lookup($value, $context);
            $this->bytes += strlen(self::encode($result, $limit - $this->bytes));

            return $result;
        }
        if (is_array($value) || $value instanceof \stdClass) {
            $fields = [];
            foreach ($value as $key => $child) {
                $fields[$key] = $this->replace($child, $context, $limit);
            }

            return is_array($value) ? $fields : (object) $fields;
        }

        return $value;
    }

    /**
     * Read only JSON object properties, named result slots and zero-based list indexes.
     *
     * @param Context $context
     */
    private static function lookup(string $reference, array $context): mixed
    {
        $value = $context;
        foreach (explode('.', substr($reference, 1, -1)) as $part) {
            if ($value instanceof \stdClass && property_exists($value, $part)) {
                $value = $value->$part;
            } elseif (is_array($value) && array_key_exists($part, $value)) {
                $value = $value[$part];
            } else {
                throw new ToolFailure('missing_reference');
            }
        }

        return $value;
    }

    /** Bound mapped JSON and normalize SDK response objects before accessing their data. */
    public static function encode(mixed $value, int $limit = self::MAX_OUTPUT_BYTES): string
    {
        try {
            $bytes = json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES,
                64
            );
        } catch (\JsonException) {
            throw new ToolFailure('invalid_workflow_value');
        }
        if (strlen($bytes) > $limit) {
            throw new ToolFailure('workflow_payload_too_large');
        }

        return $bytes;
    }
}
