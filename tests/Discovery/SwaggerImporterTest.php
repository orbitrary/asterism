<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Discovery\OpenApi\Importer;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Check the Swagger wire format and the shared Asterism input contract. */
final class SwaggerImporterTest extends TestCase
{
    /** Resolve path and body parameters from their own namespaces, even when keys overlap. */
    public function testYamlOverridesAndReferences(): void
    {
        $tools = (new Importer())->parse(<<<'YAML'
            ---
            swagger: "2.0"
            info: {title: Demo, version: '1'}
            consumes: [text/xml]
            produces: [text/plain]
            paths:
              /records/{id}:
                parameters:
                  - {$ref: '#/parameters/Id'}
                  - {name: mode, in: query, type: integer}
                post:
                  consumes: [application/json]
                  produces: [application/json]
                  parameters:
                    - {name: mode, in: query, type: string, enum: [fast, slow]}
                    - {$ref: '#/parameters/Payload'}
                  responses: {201: {description: OK}}
            parameters:
              Id: {name: id, in: path, required: true, type: integer, format: int32, minimum: 1, x-example: 3}
              Payload: {name: Record Data, in: body, required: true, description: One entry,
                        schema: {$ref: '#/definitions/Record'}}
            definitions:
              Record:
                type: object
                xml: {name: row}
                externalDocs: {url: https://ignored.example.org}
                required: [example]
                properties:
                  example: {$ref: '#/definitions/Id'}
              Id: {type: string, minLength: 3, example: demo}
            YAML);
        $tool = $tools['post_records_id'];
        self::assertSame('POST /records/{id}', $tool['description']);
        $fields = $tool['inputSchema']['properties'];
        self::assertSame(['fast', 'slow'], $fields->mode->enum);
        self::assertSame(1, $fields->id->minimum);
        self::assertSame(2147483647, $fields->id->maximum);
        self::assertEqualsCanonicalizing(['id', 'body'], $tool['inputSchema']['required']);
        self::assertSame('One entry', $fields->body->description);
        self::assertSame(['example'], $fields->body->required);
        self::assertEquals((object) ['type' => 'string', 'minLength' => 3], $fields->body->properties->example);
        self::assertSame('/records/1?mode=slow', $tool['mapping']->target(
            $tool['path'],
            (object) ['id' => 1, 'mode' => 'slow']
        ));
    }

    /** A YAML flow mapping can start with the same brace as a JSON document. */
    public function testFlowStyleYaml(): void
    {
        $tools = (new Importer())->parse(<<<'YAML'
            {swagger: '2.0', info: {title: Demo, version: '1'},
             paths: {/ok: {get: {responses: {200: {description: OK}}}}}}
            YAML);
        self::assertSame('GET', $tools['get_ok']['method']);
    }

    /** CSV is the Swagger default. Multi repeats the key and both modes encode individual values. */
    public function testJsonArrays(): void
    {
        $parameter = ['in' => 'query', 'type' => 'array', 'items' => ['type' => 'string']];
        $tool = $this->parse(['produces' => ['application/vnd.example+json'], 'parameters' => [
            ['name' => 'ids'] + $parameter,
            ['name' => 'tags', 'collectionFormat' => 'multi'] + $parameter,
            ['name' => 'labels', 'collectionFormat' => 'csv', 'minItems' => 2] + $parameter,
        ]]);
        self::assertSame(1, $tool['inputSchema']['properties']->ids->minItems);
        self::assertSame(2, $tool['inputSchema']['properties']->labels->minItems);
        self::assertSame(
            '/records?ids=x%2Cy,z&tags=a%26b&tags=c&labels=one,two',
            $tool['mapping']->target('/records', (object) [
                'ids' => ['x,y', 'z'], 'tags' => ['a&b', 'c'], 'labels' => ['one', 'two'],
            ])
        );
    }

    /** A local override can clear inherited MIME declarations. The body stays optional. */
    public function testClearedMediaAndOptionalBody(): void
    {
        $tool = $this->parse([
            'parameters' => [['name' => 'data', 'in' => 'body', 'schema' => ['type' => 'string']]],
            'consumes' => [], 'produces' => [],
        ], ['consumes' => ['text/plain'], 'produces' => ['text/plain']]);
        self::assertTrue($tool['mapping']->hasBody);
        self::assertArrayNotHasKey('required', $tool['inputSchema']);
    }

    /**
     * Keep unsupported inputs out of the callable catalog without losing supported neighbors.
     *
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $root
     */
    #[DataProvider('unsupported')]
    public function testUnsupported(array $operation, string $reason, array $root = []): void
    {
        self::assertSame(['name' => 'save', 'error' => $reason], $this->parse($operation, $root));
    }

    /** @return iterable<string, array{array<string, mixed>, string, 2?: array<string, mixed>}> */
    public static function unsupported(): iterable
    {
        $field = ['in' => 'query', 'name' => 'q', 'type' => 'string'];
        $body = ['in' => 'body', 'name' => 'data', 'schema' => ['type' => 'string']];
        $payload = ['parameters' => [$body]];
        yield 'form' => [['parameters' => [['in' => 'formData'] + $field]], 'unsupported_parameter'];
        yield 'header' => [['parameters' => [['in' => 'header'] + $field]], 'unsupported_parameter'];
        yield 'duplicate' => [['parameters' => [$field, $field]], 'duplicate_parameter'];
        yield 'type' => [['parameters' => [['type' => 'file'] + $field]], 'unsupported_parameter_type'];
        yield 'constraint' => [['parameters' => [['pattern' => '^x'] + $field]], 'unsupported_upstream_schema'];
        yield 'mixed dialect' => [['requestBody' => []], 'unsupported_request_body'];
        yield 'malformed' => [['parameters' => [['required' => 1] + $field]], 'unsupported_parameter'];
        yield 'ambiguous' => [['parameters' => [$body, ['name' => 'body'] + $field]], 'ambiguous_request_body'];
        yield 'two bodies' => [['parameters' => [$body, ['name' => 'other'] + $body]], 'ambiguous_request_body'];
        yield 'content type' => [$payload, 'unsupported_request_body', ['consumes' => ['text/xml']]];
        yield 'null required' => [
            ['parameters' => [['required' => null] + $body]], 'unsupported_request_body',
        ];
        yield 'null consumes' => [$payload + ['consumes' => null], 'unsupported_request_body'];
        yield 'malformed subtype' => [['produces' => ['invalid+json']], 'unsupported_response_type'];
        yield 'unsupported extension' => [
            ['parameters' => [['x-nullable' => true] + $field]], 'unsupported_upstream_schema',
        ];
        yield 'output' => [['produces' => ['text/plain']], 'unsupported_response_type'];
        yield 'malformed media' => [['produces' => 'application/json'], 'unsupported_response_type'];
        yield 'missing schema' => [['parameters' => [['in' => 'body', 'name' => 'x']]], 'unsupported_request_body'];
        yield 'unsupported encoding' => [['parameters' => [[
            'collectionFormat' => 'pipes', 'type' => 'array', 'items' => ['type' => 'string'],
        ] + $field]], 'unsupported_parameter'];
        yield 'cycle' => [
            ['parameters' => [['$ref' => '#/parameters/Loop']]], 'unsupported_reference',
            ['parameters' => ['Loop' => ['$ref' => '#/parameters/Loop']]],
        ];
        foreach (['other.yml#/definitions/X', '#/components/schemas/X', '#/parameters/X'] as $ref) {
            yield $ref => [['parameters' => [['schema' => ['$ref' => $ref]] + $body]], 'unsupported_reference'];
        }
    }

    /** A document must declare exactly one supported dialect. */
    #[DataProvider('versions')]
    public function testInvalidVersion(string $version): void
    {
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('invalid_openapi');
        (new Importer())->parse("$version\ninfo: {title: Demo, version: '1'}\npaths: {}");
    }

    /** @return iterable<array{string}> */
    public static function versions(): iterable
    {
        yield ["swagger: '2.0'\nopenapi: 3.1.0"];
        yield ["swagger: null\nopenapi: 3.1.0"];
        yield ["swagger: '2.0'\nopenapi: null"];
        yield ["swagger: '2.1'"];
        yield ["swagger: '1.2'"];
    }

    /**
     * Import a synthetic JSON operation alongside a known good one.
     *
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $root
     * @return array<string, mixed>
     */
    private function parse(array $operation, array $root = []): array
    {
        $base = ['responses' => ['200' => ['description' => 'OK']]];
        $tools = (new Importer())->parse(json_encode($root + [
            'swagger' => '2.0', 'info' => ['title' => 'Demo', 'version' => '1'],
            'paths' => [
                '/records' => ['post' => $operation + ['operationId' => 'save'] + $base],
                '/alive' => ['get' => ['operationId' => 'alive', 'produces' => ['application/json']] + $base],
            ],
        ], JSON_THROW_ON_ERROR));
        self::assertSame('GET', $tools['alive']['method']);

        return $tools['save'];
    }
}
