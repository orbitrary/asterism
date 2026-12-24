<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Gateway\ToolFailure;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Exceptions\SchemaException;

/** Restrict upstream input schemas to the intersection understood by Asterism and OpenAPI. */
final readonly class InputContract
{
    private const MAX_BYTES = 131072;
    private const MAX_DEPTH = 24;
    private const BOUNDS = [
        ['minimum', 'maximum'],
        ['minLength', 'maxLength'],
        ['minItems', 'maxItems'],
        ['minProperties', 'maxProperties'],
    ];

    private \stdClass $contract;
    private CompliantValidator $validator;

    public function __construct()
    {
        $schema = json_decode(
            file_get_contents(__DIR__ . '/../../resources/asterism.schema.json'),
            flags: JSON_THROW_ON_ERROR
        );
        $this->contract = (object) ['$defs' => $schema->{'$defs'}, '$ref' => '#/$defs/input'];
        $this->validator = new CompliantValidator();
    }

    /**
     * @param array<string, mixed> $schema
     * @throws ToolFailure if any field cannot be validated without losing a constraint
     */
    public function validate(array $schema): void
    {
        try {
            $json = json_encode($schema, JSON_THROW_ON_ERROR, self::MAX_DEPTH);
            if (strlen($json) > self::MAX_BYTES) {
                throw new ToolFailure('unsupported_upstream_schema', 503);
            }
            $input = json_decode($json, depth: self::MAX_DEPTH + 1, flags: JSON_THROW_ON_ERROR);
            if (!$this->validator->validate($input, $this->contract)->isValid()) {
                throw new ToolFailure('unsupported_upstream_schema', 503);
            }
            $this->checkConstraints($input);
        } catch (\JsonException | SchemaException) {
            throw new ToolFailure('unsupported_upstream_schema', 503);
        }
    }

    /** Check relationships between values after the keyword allowlist has passed. */
    private function checkConstraints(\stdClass $node): void
    {
        foreach (self::BOUNDS as [$min, $max]) {
            if (isset($node->$min, $node->$max) && $node->$min > $node->$max) {
                throw new ToolFailure('unsupported_upstream_schema', 503);
            }
        }
        if ('object' === $node->type) {
            $this->checkFields($node);
        } elseif ('array' === $node->type) {
            $this->checkConstraints($node->items);
        } elseif (isset($node->default) || isset($node->enum)) {
            $this->checkChoices($node);
        }
    }

    /** Required and available fields must fit the declared object size. */
    private function checkFields(\stdClass $object): void
    {
        $fields = (array) ($object->properties ?? []);
        $required = $object->required ?? [];
        if (count($required) > ($object->maxProperties ?? PHP_INT_MAX)) {
            throw new ToolFailure('unsupported_upstream_schema', 503);
        }
        if (
            false === ($object->additionalProperties ?? true)
            && (array_diff($required, array_keys($fields)) || count($fields) < ($object->minProperties ?? 0))
        ) {
            throw new ToolFailure('unsupported_upstream_schema', 503);
        }
        foreach ($fields as $field) {
            $this->checkConstraints($field);
        }
    }

    /** Validate defaults and enum members against their declared type and bounds. */
    private function checkChoices(\stdClass $field): void
    {
        $validator = new CompliantValidator();
        $values = $field->enum ?? [];
        if (isset($field->default)) {
            $values[] = $field->default;
        }
        foreach ($values as $value) {
            if (!$validator->validate($value, $field)->isValid()) {
                throw new ToolFailure('unsupported_upstream_schema', 503);
            }
        }
    }
}
