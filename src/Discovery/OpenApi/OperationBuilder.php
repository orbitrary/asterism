<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Catalog\HttpMapping;
use App\Gateway\ToolFailure;

/** Build one shared gateway contract from a Swagger or OpenAPI operation. */
final readonly class OperationBuilder
{
    private References $references;
    private OpenApiReader|SwaggerReader $reader;
    private bool $requiresResponses;

    /** Share a bounded reference resolver across all operations in this document. */
    public function __construct(\stdClass $document)
    {
        $this->references = new References($document);
        $this->reader = isset($document->swagger)
            ? new SwaggerReader($this->references, $document)
            : new OpenApiReader($this->references);
        $this->requiresResponses = isset($document->swagger) || str_starts_with($document->openapi, '3.0.');
    }

    /**
     * @return array{
     *     description: string, method: string, path: string, mapping: HttpMapping, inputSchema: array<string, mixed>
     * }
     */
    public function build(string $method, string $path, \stdClass $item, \stdClass $operation): array
    {
        if (!in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
            throw new ToolFailure('unsupported_method', 503);
        }
        $checkResponses = $this->requiresResponses || property_exists($operation, 'responses');
        if ($checkResponses && !($operation->responses ?? null) instanceof \stdClass) {
            throw new ToolFailure('invalid_operation', 503);
        }

        // Operation parameters override the same name and location inherited from the path.
        $parameters = $this->index($operation) + $this->index($item);
        $inputs = $this->reader->read($operation, $parameters);
        $mapping = $inputs->mapping();
        $this->checkPath($path, $mapping->pathParameters);
        if ('get' === $method && $mapping->hasBody) {
            throw new ToolFailure('ambiguous_request_body', 503);
        }

        return [
            'description' => $this->description($operation, $method, $path),
            'method' => strtoupper($method), 'path' => $path,
            'mapping' => $mapping, 'inputSchema' => $inputs->schema(),
        ];
    }

    /** Prefer a useful summary over long documentation. Generated operations may leave both blank. */
    private function description(\stdClass $operation, string $method, string $path): string
    {
        foreach ([$operation->summary ?? '', $operation->description ?? ''] as $text) {
            if (!is_string($text)) {
                throw new ToolFailure('invalid_operation', 503);
            }
            if ('' !== trim($text)) {
                return $text;
            }
        }

        return strtoupper($method) . ' ' . $path;
    }

    /**
     * Disallow duplicates in a single declaration before merging the two scopes.
     *
     * @return array<string, \stdClass> Parameters keyed by location and name.
     */
    private function index(\stdClass $node): array
    {
        if (!property_exists($node, 'parameters')) {
            return [];
        }
        if (!is_array($node->parameters) || count($node->parameters) > 256) {
            throw new ToolFailure('invalid_parameters', 503);
        }
        $result = [];
        foreach ($node->parameters as $raw) {
            $param = $this->references->resolve($raw, 'parameters');
            if (
                !is_string($param->name ?? null) || '' === trim($param->name)
                || !in_array($param->in ?? null, ['path', 'query', 'body'], true)
                // A Swagger body name is a documentation label. It never becomes an argument or URL key.
                || ('body' !== $param->in && !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}\z/', $param->name))
            ) {
                throw new ToolFailure('unsupported_parameter', 503);
            }
            $key = $param->in . ':' . $param->name;
            if (isset($result[$key])) {
                throw new ToolFailure('duplicate_parameter', 503);
            }
            $result[$key] = $param;
        }

        return $result;
    }

    /**
     * Allow literal segments or one complete path placeholder per segment.
     *
     * @param list<string> $parameters
     */
    private function checkPath(string $path, array $parameters): void
    {
        if (strlen($path) > 2048 || !str_starts_with($path, '/') || str_contains($path, '//')) {
            throw new ToolFailure('unsupported_path', 503);
        }
        $names = [];
        if ('/' !== $path) {
            foreach (explode('/', trim($path, '/')) as $part) {
                if (preg_match('/\A\{([a-zA-Z0-9_.-]+)\}\z/', $part, $match)) {
                    $names[] = $match[1];
                } elseif (!preg_match('/\A[a-zA-Z0-9_~-][a-zA-Z0-9._~-]*\z/', $part)) {
                    throw new ToolFailure('unsupported_path', 503);
                }
            }
        }
        if (array_diff($names, $parameters) || array_diff($parameters, $names)) {
            throw new ToolFailure('unbound_path_parameter', 503);
        }
    }
}
