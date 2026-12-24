<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Catalog\HttpMapping;
use App\Gateway\ToolFailure;

/** Collect one operation's public fields and private wire locations together. */
final class OperationInputs
{
    private const SCALARS = ['string', 'number', 'integer', 'boolean'];

    /** @var array<string, \stdClass> */
    private array $properties = [];
    /** @var list<string> */
    private array $required = [];
    /** @var array{path: list<string>, query: list<string>} */
    private array $locations = ['path' => [], 'query' => []];
    /** @var array<string, bool> */
    private array $arrays = [];
    private bool $hasBody = false;

    /** Bind only scalar path segments and scalar or flat array query arguments. */
    public function parameter(\stdClass $parameter, \stdClass $schema, bool $repeat): void
    {
        $name = $parameter->name;
        $in = $parameter->in;
        if ('body' === $name && $this->hasBody) {
            throw new ToolFailure('ambiguous_request_body', 503);
        }
        if (
            isset($this->properties[$name]) || !isset($this->locations[$in])
            || ('path' === $in && true !== ($parameter->required ?? false))
            || (property_exists($parameter, 'required') && !is_bool($parameter->required))
        ) {
            throw new ToolFailure('unsupported_parameter', 503);
        }
        if (!in_array($schema->type ?? null, self::SCALARS, true)) {
            $this->queryArray($name, $in, $schema, $repeat);
        }
        if (!isset($schema->description) && is_string($parameter->description ?? null)) {
            $schema->description = $parameter->description;
        }
        $this->properties[$name] = $schema;
        $this->locations[$in][] = $name;
        if ($parameter->required ?? false) {
            $this->required[] = $name;
        }
    }

    /** Empty query arrays have no unambiguous representation. */
    private function queryArray(string $name, string $in, \stdClass $schema, bool $repeat): void
    {
        if (
            'query' !== $in || 'array' !== ($schema->type ?? null)
            || !in_array($schema->items->type ?? null, self::SCALARS, true)
        ) {
            throw new ToolFailure('unsupported_parameter_type', 503);
        }
        if (!property_exists($schema, 'minItems') || in_array($schema->minItems, [0, 0.0], true)) {
            $schema->minItems = 1;
        }
        $this->arrays[$name] = $repeat;
    }

    /** One JSON payload occupies the reserved body field regardless of its documentation name. */
    public function body(\stdClass $body, \stdClass $schema): void
    {
        if (isset($this->properties['body'])) {
            throw new ToolFailure('ambiguous_request_body', 503);
        }
        if (property_exists($body, 'required') && !is_bool($body->required)) {
            throw new ToolFailure('unsupported_request_body', 503);
        }
        if (!isset($schema->description) && is_string($body->description ?? null)) {
            $schema->description = $body->description;
        }
        $this->hasBody = true;
        $this->properties['body'] = $schema;
        if ($body->required ?? false) {
            $this->required[] = 'body';
        }
    }

    /** @return array<string, mixed> The only arguments accepted by both gateway transports. */
    public function schema(): array
    {
        $schema = ['type' => 'object', 'properties' => (object) $this->properties, 'additionalProperties' => false];
        if ($this->required) {
            $schema['required'] = $this->required;
        }

        return $schema;
    }

    /** Keep serialization instructions internal to HTTP execution. */
    public function mapping(): HttpMapping
    {
        return new HttpMapping($this->locations['path'], $this->locations['query'], $this->hasBody, $this->arrays);
    }
}
