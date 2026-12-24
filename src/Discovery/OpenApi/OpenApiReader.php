<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Gateway\ToolFailure;

/** Read OpenAPI 3.0 and 3.1 parameters and JSON request bodies. */
final readonly class OpenApiReader
{
    public function __construct(private References $references)
    {
    }

    /**
     * @param array<string, \stdClass> $parameters Resolved path and operation declarations.
     */
    public function read(\stdClass $operation, array $parameters): OperationInputs
    {
        $inputs = new OperationInputs();
        foreach ($parameters as $parameter) {
            if (!$this->supported($parameter)) {
                throw new ToolFailure('unsupported_parameter', 503);
            }
            $schema = $this->references->schema($parameter->schema ?? null);
            $inputs->parameter($parameter, $schema, $parameter->explode ?? true);
        }
        if (property_exists($operation, 'requestBody')) {
            $body = $this->references->resolve($operation->requestBody, 'requestBodies');
            $json = $body->content->{'application/json'} ?? null;
            if (!$json instanceof \stdClass || !isset($json->schema)) {
                throw new ToolFailure('unsupported_request_body', 503);
            }
            $inputs->body($body, $this->references->schema($json->schema));
        }

        return $inputs;
    }

    /** Never derive request headers, cookies or nonstandard serialization from arguments. */
    private function supported(\stdClass $parameter): bool
    {
        $style = 'path' === $parameter->in ? 'simple' : 'form';

        return 'body' !== $parameter->in
            && (!property_exists($parameter, 'explode') || is_bool($parameter->explode))
            && (!property_exists($parameter, 'style') || $parameter->style === $style)
            && !property_exists($parameter, 'content')
            && (!property_exists($parameter, 'allowReserved') || false === $parameter->allowReserved);
    }
}
