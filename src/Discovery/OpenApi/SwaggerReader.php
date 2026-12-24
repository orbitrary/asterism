<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Gateway\ToolFailure;

/** Bind Swagger 2.0 declarations directly to the gateway's JSON and HTTP arguments. */
final readonly class SwaggerReader
{
    private bool $consumes;
    private bool $produces;

    /** Resolve document defaults once. An operation may override either list independently. */
    public function __construct(private References $references, \stdClass $document)
    {
        $this->consumes = $this->supportsJson($document, 'consumes');
        $this->produces = $this->supportsJson($document, 'produces');
    }

    /**
     * @param array<string, \stdClass> $parameters Resolved path and operation declarations.
     */
    public function read(\stdClass $operation, array $parameters): OperationInputs
    {
        if (!$this->supportsJson($operation, 'produces', $this->produces)) {
            throw new ToolFailure('unsupported_response_type', 503);
        }
        if (property_exists($operation, 'requestBody')) {
            throw new ToolFailure('unsupported_request_body', 503);
        }
        $inputs = new OperationInputs();
        foreach ($parameters as $parameter) {
            if ('body' === $parameter->in) {
                if (!isset($parameter->schema) || !$this->supportsJson($operation, 'consumes', $this->consumes)) {
                    throw new ToolFailure('unsupported_request_body', 503);
                }
                $inputs->body($parameter, $this->references->schema($parameter->schema));
            } else {
                $this->parameter($inputs, $parameter);
            }
        }

        return $inputs;
    }

    /** Keep constraints on inline types. Unsupported keywords still reach the shared schema allowlist. */
    private function parameter(OperationInputs $inputs, \stdClass $parameter): void
    {
        $array = 'array' === ($parameter->type ?? null);
        if (
            property_exists($parameter, 'collectionFormat')
            && (!$array || !in_array($parameter->collectionFormat, ['csv', 'multi'], true))
        ) {
            throw new ToolFailure('unsupported_parameter', 503);
        }
        $schema = clone $parameter;
        unset($schema->in, $schema->name, $schema->required, $schema->collectionFormat);
        $inputs->parameter(
            $parameter,
            $this->references->schema($schema),
            'multi' === ($parameter->collectionFormat ?? 'csv')
        );
    }

    /** Missing or cleared lists allow JSON. Only responses may use a JSON subtype. */
    private function supportsJson(\stdClass $node, string $key, bool $fallback = true): bool
    {
        if (!property_exists($node, $key)) {
            return $fallback;
        }
        $types = $node->$key;
        if (!is_array($types)) {
            return false;
        }
        $supported = [] === $types;
        foreach ($types as $type) {
            if (!is_string($type)) {
                return false;
            }
            $mime = strtolower(trim(explode(';', $type, 2)[0]));
            if (
                in_array($mime, ['application/json', 'application/*', '*/*'], true)
                || ('produces' === $key && preg_match('~\Aapplication/[a-z0-9!#$&^_.+-]+\+json\z~', $mime))
            ) {
                $supported = true;
            }
        }

        return $supported;
    }
}
