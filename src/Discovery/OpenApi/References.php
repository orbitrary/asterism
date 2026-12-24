<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Gateway\ToolFailure;

/** Expand component references in a single document without a file or network resolver. */
final class References
{
    private int $expandedBytes = 0;
    private int $references = 0;

    public function __construct(private readonly \stdClass $document)
    {
    }

    /** Follow only same-kind component aliases. Sibling keywords must never be dropped. */
    public function resolve(mixed $node, string $kind): \stdClass
    {
        $swagger = isset($this->document->swagger);
        $group = $swagger && 'schemas' === $kind ? 'definitions' : $kind;
        $prefix = $swagger ? '#/' : '#/components/';
        $root = $swagger ? $this->document : ($this->document->components ?? null);
        $seen = [];
        while ($node instanceof \stdClass && property_exists($node, '$ref')) {
            $ref = $node->{'$ref'};
            if (
                !is_string($ref) || count((array) $node) > 1 || isset($seen[$ref]) || count($seen) >= 16
                || !preg_match('~\A' . $prefix . $group . '/([A-Za-z0-9._-]+)\z~', $ref, $match)
            ) {
                throw new ToolFailure('unsupported_reference', 503);
            }
            $seen[$ref] = true;
            $node = $root->$group->{$match[1]} ?? null;
            if (!$node instanceof \stdClass) {
                throw new ToolFailure('missing_component', 503);
            }
            $this->expandedBytes += strlen(json_encode($node, JSON_THROW_ON_ERROR));
            if (++$this->references > 10000 || $this->expandedBytes > 8_388_608) {
                throw new ToolFailure('discovery_limit', 503);
            }
        }
        if (!$node instanceof \stdClass) {
            throw new ToolFailure('invalid_' . $kind, 503);
        }

        return $node;
    }

    /** Resolve only schema positions. Property names and literal values are data. */
    public function schema(mixed $node, int $depth = 0): \stdClass
    {
        if ($depth > 16) {
            throw new ToolFailure('unsupported_reference', 503);
        }
        $schema = clone $this->resolve($node, 'schemas');
        // Drop schema annotations only. A property named "example" remains a real input.
        unset($schema->example, $schema->examples, $schema->{'x-example'}, $schema->xml, $schema->externalDocs);
        if (property_exists($schema, 'properties')) {
            if (!$schema->properties instanceof \stdClass) {
                throw new ToolFailure('unsupported_upstream_schema', 503);
            }
            $properties = new \stdClass();
            foreach (get_object_vars($schema->properties) as $key => $property) {
                $properties->$key = $this->schema($property, $depth + 1);
            }
            $schema->properties = $properties;
        }
        if (property_exists($schema, 'items')) {
            $schema->items = $this->schema($schema->items, $depth + 1);
        }

        if (property_exists($schema, 'allOf')) {
            $branches = $schema->allOf;
            unset($schema->allOf);
            if (!is_array($branches) || !$branches || count($branches) > 16) {
                throw new ToolFailure('unsupported_upstream_schema', 503);
            }
            foreach ($branches as $branch) {
                SchemaProjection::intersect($schema, $this->schema($branch, $depth + 1));
            }
        }
        SchemaProjection::integerBounds($schema);

        return $schema;
    }
}
