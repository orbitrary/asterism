<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Discovery\OpenApi\Importer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercise OpenAPI projection with malformed branches and alternate query styles. */
final class OpenApiProjectionTest extends TestCase
{
    /** Ignore documentation in schema positions while keeping literal names, defaults and bounds. */
    public function testAnnotations(): void
    {
        $tools = (new Importer())->parse(<<<'YAML'
            openapi: 3.1.0
            info: {title: Demo, version: '1'}
            paths:
              /records:
                post:
                  summary: ' '
                  description: Create record
                  requestBody:
                    content:
                      application/json:
                        schema:
                          type: object
                          example: {example: abc}
                          properties:
                            example: {type: string, default: abc, examples: [xyz], minLength: 3}
                get:
                  parameters:
                    - name: filter
                      in: query
                      schema: {type: string, pattern: '^[a-z]+$', example: abc}
            YAML);
        self::assertSame('Create record', $tools['post_records']['description']);
        $body = $tools['post_records']['inputSchema']['properties']->body;
        self::assertObjectNotHasProperty('example', $body);
        $field = (object) ['type' => 'string', 'default' => 'abc', 'minLength' => 3];
        self::assertEquals($field, $body->properties->example);
        self::assertSame('unsupported_upstream_schema', $tools['get_records']['error']);
    }

    /** A component used in the body keeps its original bounds when also used in a query. */
    public function testArrayEncodingAndIsolation(): void
    {
        $tools = (new Importer())->parse(<<<'YAML'
            openapi: 3.1.0
            info: {title: Planner, version: '1'}
            paths:
              /search:
                post:
                  parameters:
                    - {name: tags, in: query, schema: {$ref: '#/components/schemas/Tags'}}
                    - {name: packed, in: query, explode: false, schema: {$ref: '#/components/schemas/Tags'}}
                  requestBody:
                    content:
                      application/json:
                        schema: {$ref: '#/components/schemas/Tags'}
            components:
              schemas:
                Tags: {type: array, items: {type: string}, minItems: 0}
            YAML);
        $tool = $tools['post_search'];
        $fields = $tool['inputSchema']['properties'];
        self::assertSame(1, $fields->tags->minItems);
        self::assertSame(1, $fields->packed->minItems);
        self::assertSame(0, $fields->body->minItems);
        $args = (object) ['tags' => ['a', 'b'], 'packed' => ['a,b', 'c&d=e+f']];
        self::assertSame(
            '/search?tags=a&tags=b&packed=a%2Cb,c%26d%3De%2Bf',
            $tool['mapping']->target('/search', $args),
        );
        self::assertSame('/search', $tool['mapping']->target('/search', new \stdClass()));
    }

    /**
     * Reject unsupported wire mappings without dropping constraints or other operations.
     *
     * @param array{schema: array<string, mixed>, in?: string, style?: string} $parameter
     */
    #[DataProvider('unsupportedParameters')]
    public function testUnsupportedParameter(array $parameter, string $reason): void
    {
        $name = 'fetch';
        $path = 'path' === ($parameter['in'] ?? null) ? '/issues/{id}' : '/issues';
        $operation = [
            'operationId' => $name,
            'parameters' => [$parameter + ['name' => 'id', 'in' => 'query', 'required' => true]],
        ];
        $document = [
            'openapi' => '3.1.0', 'info' => ['title' => 'Demo', 'version' => '1'],
            'paths' => [
                $path => ['get' => $operation],
                '/safe' => ['get' => ['operationId' => 'list']],
            ],
        ];
        $tools = (new Importer())->parse(json_encode($document, JSON_THROW_ON_ERROR));
        self::assertSame(['name' => $name, 'error' => $reason], $tools[$name]);
        self::assertSame('GET', $tools['list']['method']);
    }

    /** @return iterable<string, array{array{schema: array<string, mixed>, in?: string, style?: string}, string}> */
    public static function unsupportedParameters(): iterable
    {
        $array = ['type' => 'array', 'items' => ['type' => 'string']];
        yield 'path arrays' => [['in' => 'path', 'schema' => $array], 'unsupported_parameter_type'];
        yield 'nested arrays' => [['schema' => ['type' => 'array', 'items' => $array]], 'unsupported_parameter_type'];
        yield 'unknown style' => [['style' => 'deepObject', 'schema' => $array], 'unsupported_parameter'];
        yield 'empty only' => [['schema' => $array + ['maxItems' => 0]], 'unsupported_upstream_schema'];
        $integer = ['type' => 'integer', 'format' => 'int64'];
        yield 'unrepresentable interval' => [
            ['schema' => $integer + ['minimum' => 9007199254740992]],
            'unsupported_upstream_schema',
        ];
        yield 'imprecise bound' => [['schema' => $integer + ['maximum' => 1e30]], 'unsupported_upstream_schema'];
        yield 'unsupported format' => [
            ['schema' => ['type' => 'integer', 'format' => 'other']],
            'unsupported_upstream_schema',
        ];
        yield 'invalid URI default' => [['schema' => [
            'type' => 'string', 'format' => 'uri', 'default' => '/relative',
        ]], 'unsupported_upstream_schema'];
        yield 'external branch' => [['schema' => ['allOf' => [['$ref' => 'other.json']]]], 'unsupported_reference'];
        foreach (
            [
                'no branches' => [],
                'too many branches' => array_fill(0, 17, ['type' => 'string']),
                'different types' => [['type' => 'integer'], ['type' => 'string']],
                'competing bounds' => [['type' => 'string', 'minLength' => 4], ['minLength' => 2]],
                'unsupported constraint' => [['type' => 'string'], ['pattern' => '.*']],
                'closed branch' => [
                    ['type' => 'object', 'additionalProperties' => false],
                    ['type' => 'object', 'properties' => ['label' => ['type' => 'string']]],
                ],
                'competing properties' => [
                    ['type' => 'object', 'properties' => ['label' => ['type' => 'string']]],
                    ['type' => 'object', 'properties' => ['label' => ['type' => 'number']]],
                ],
            ] as $description => $branches
        ) {
            yield $description => [['schema' => ['allOf' => $branches]], 'unsupported_upstream_schema'];
        }
    }
}
