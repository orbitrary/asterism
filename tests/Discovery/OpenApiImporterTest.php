<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Catalog\HttpMapping;
use App\Catalog\OpenApiSource;
use App\Discovery\OpenApi\Importer;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercise OpenAPI import independently of transport and catalog caching. */
final class OpenApiImporterTest extends TestCase
{
    private const RESPONSES = ['responses' => ['200' => ['description' => 'OK']]];

    /** A local component can nest arrays of referenced objects without losing constraints. */
    public function testYamlComponentsAndParameterOverrides(): void
    {
        $tools = (new Importer())->parse(<<<'YAML'
            openapi: 3.1.0
            info: {title: Planner, version: '1'}
            servers: [{url: 'https://unused.example.org'}]
            paths:
              /projects/{id}/issues:
                parameters:
                  - {$ref: '#/components/parameters/Id'}
                  - {in: query, name: notify, schema: {type: string}}
                patch:
                  summary: Update issues
                  parameters:
                    - {in: query, name: notify, schema: {type: boolean}}
                  requestBody: {$ref: '#/components/requestBodies/Update'}
                  responses: {'200': {description: OK}}
            components:
              parameters:
                Id: {in: path, name: id, required: true, schema: {type: integer, minimum: 1}}
              requestBodies:
                Update:
                  required: true
                  content:
                    application/json:
                      schema:
                        type: array
                        minItems: 1
                        items: {$ref: '#/components/schemas/Issue'}
              schemas:
                Issue:
                  type: object
                  required: [priority]
                  properties:
                    priority: {$ref: '#/components/schemas/Priority'}
                Priority: {type: string, enum: [low, high]}
            YAML);

        $tool = $tools['patch_projects_id_issues'];
        self::assertSame('Update issues', $tool['description']);
        self::assertSame('PATCH', $tool['method']);
        self::assertSame('/projects/{id}/issues', $tool['path']);
        self::assertEquals(new HttpMapping(['id'], ['notify'], true), $tool['mapping']);
        $schema = $tool['inputSchema'];
        self::assertFalse($schema['additionalProperties']);
        self::assertEqualsCanonicalizing(['id', 'body'], $schema['required']);
        $fields = $schema['properties'];
        self::assertSame('boolean', $fields->notify->type);
        self::assertSame(1, $fields->id->minimum);
        self::assertSame(1, $fields->body->minItems);
        self::assertSame(['priority'], $fields->body->items->required);
        self::assertSame(['low', 'high'], $fields->body->items->properties->priority->enum);
    }

    /** OpenAPI 3.1 permits operations without a responses object. */
    public function testResponsesByVersion(): void
    {
        $paths = ['/a' => ['get' => (object) ['operationId' => 'fetch']]];
        $importer = new Importer();
        self::assertSame('invalid_operation', $importer->parse(self::document($paths))['fetch']['error']);
        self::assertSame('GET', $importer->parse(self::document($paths, '3.1.0'))['fetch']['method']);
    }

    /** Reject structurally unsafe documents before publishing any result. */
    #[DataProvider('invalidDocuments')]
    public function testInvalidDocument(string $document, string $reason): void
    {
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage($reason);
        (new Importer())->parse($document);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidDocuments(): iterable
    {
        yield 'malformed JSON' => ['{"openapi":', 'invalid_openapi'];
        yield 'malformed YAML' => ['openapi: [', 'invalid_openapi'];
        yield 'unsupported version' => [self::document([], '3.2.0'), 'invalid_openapi'];
        yield 'list of paths' => [
            '{"openapi":"3.0.3","info":{"title":"A","version":"1"},"paths":[]}',
            'invalid_openapi',
        ];
        yield 'YAML alias' => ["openapi: 3.0.3\ninfo: &a {title: A, version: '1'}\npaths: *a", 'invalid_openapi'];
        yield 'external path' => [self::document(['/a' => ['$ref' => 'other.yaml#/paths']]), 'unsupported_path_item'];
        yield 'invalid ID' => [self::document(['/a' => ['get' => ['operationId' => false]]]), 'invalid_operation_id'];
        yield 'null ID' => [self::document(['/a' => ['get' => ['operationId' => null]]]), 'invalid_operation_id'];
        yield 'duplicate ID' => [self::document([
            '/a' => ['get' => self::RESPONSES + ['operationId' => 'save']],
            '/b' => ['post' => self::RESPONSES + ['operationId' => 'save']],
        ]), 'invalid_upstream_catalog'];
        yield 'generated ID collision' => [self::document([
            '/a/b' => ['get' => self::RESPONSES],
            '/a-b' => ['get' => self::RESPONSES],
        ]), 'invalid_upstream_catalog'];
    }

    /** Enforce the byte cap before parsing a document. */
    public function testDocumentSize(): void
    {
        $this->expectExceptionMessage('specification_too_large');
        (new Importer())->parse(str_repeat(' ', OpenApiSource::MAX_BYTES + 1));
    }

    /** Published descriptions must never echo an upstream credential. */
    public function testCredentialEcho(): void
    {
        $document = self::document(['/a' => ['get' => self::RESPONSES + ['summary' => 'sample/token']]]);
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('invalid_upstream_catalog');
        (new Importer())->parse($document, 'sample/token');
    }

    /** Repeated local references must respect the total expansion budget. */
    public function testReferenceBudget(): void
    {
        $fields = array_fill_keys(range(1, 100), ['$ref' => '#/components/schemas/Id']);
        $body = self::body(['type' => 'object', 'properties' => $fields]);
        $document = json_decode(self::document(['/a' => ['post' => self::RESPONSES + $body]]));
        $document->components->schemas->Id->description = str_repeat('x', 90_000);
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('discovery_limit');
        (new Importer())->parse(json_encode($document, JSON_THROW_ON_ERROR));
    }

    /**
     * A rejected operation contributes only its name and a controlled reason.
     *
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('unsupportedOperations')]
    public function testUnsupportedOperation(string $path, array $attributes, string $reason): void
    {
        $operation = self::RESPONSES + ['operationId' => 'unsupported'] + $attributes;
        $document = self::document([
            $path => ['post' => $operation],
            '/valid' => ['get' => self::RESPONSES + ['operationId' => 'fetch']],
        ]);
        $tools = (new Importer())->parse($document);
        self::assertSame(['name' => 'unsupported', 'error' => $reason], $tools['unsupported']);
        self::assertSame('GET', $tools['fetch']['method']);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function unsupportedOperations(): iterable
    {
        foreach (['//other.example.org/x', '/a/../b', '/a/%2E%2E/b', '/a?query=1', '/a#fragment', '/a\\b'] as $path) {
            yield $path => [$path, [], 'unsupported_path'];
        }
        yield 'unbound parameter' => ['/a/{id}', [], 'unbound_path_parameter'];
        $parameter = ['name' => 'id', 'schema' => ['type' => 'string']];
        foreach (['header', 'cookie', 'path'] as $location) {
            yield $location => ['/a', ['parameters' => [$parameter + ['in' => $location]]], 'unsupported_parameter'];
        }
        $query = $parameter + ['in' => 'query'];
        yield 'duplicate' => ['/a', ['parameters' => [$query, $query]], 'duplicate_parameter'];
        yield 'null required' => ['/a', ['parameters' => [$query + ['required' => null]]], 'unsupported_parameter'];
        yield 'invalid explode' => ['/a', ['parameters' => [$query + ['explode' => 'yes']]], 'unsupported_parameter'];
        yield 'null body flag' => [
            '/a',
            ['requestBody' => ['required' => null] + self::body(['type' => 'string'])['requestBody']],
            'unsupported_request_body',
        ];
        yield 'reserved' => ['/a', ['parameters' => [$query + ['allowReserved' => true]]], 'unsupported_parameter'];
        yield 'ambiguous' => ['/a/{id}', [
            'parameters' => [$query, $parameter + ['in' => 'path', 'required' => true]],
        ], 'unsupported_parameter'];
        yield 'external parameter' => [
            '/a',
            ['parameters' => [['$ref' => 'https://other.example.org']]],
            'unsupported_reference',
        ];
        yield 'file request body' => ['/a', ['requestBody' => ['$ref' => './body.yaml']], 'unsupported_reference'];
        yield 'missing reference' => [
            '/a',
            self::body(['$ref' => '#/components/schemas/Missing']),
            'missing_component',
        ];
        yield 'cycle' => ['/a', self::body(['$ref' => '#/components/schemas/Cycle']), 'unsupported_reference'];
        yield 'sibling constraint' => [
            '/a',
            self::body(['$ref' => '#/components/schemas/Id', 'minLength' => 3]),
            'unsupported_reference',
        ];
        yield 'unsupported keyword' => [
            '/a',
            self::body(['type' => 'string', 'pattern' => '^[a-z]$']),
            'unsupported_upstream_schema',
        ];
        yield 'invalid shape' => [
            '/a',
            self::body(['type' => 'object', 'properties' => []]),
            'unsupported_upstream_schema',
        ];
    }

    /**
     * Wrap an input contract in an OpenAPI JSON request body.
     *
     * @param array<string, mixed> $schema
     * @return array{requestBody: array{content: array{'application/json': array{schema: array<string, mixed>}}}}
     */
    private static function body(array $schema): array
    {
        return ['requestBody' => ['content' => ['application/json' => ['schema' => $schema]]]];
    }

    /**
     * Keep an unused cyclic schema to check that references expand only as needed.
     *
     * @param array<string, array<string, mixed>> $paths
     */
    private static function document(array $paths, string $version = '3.0.3'): string
    {
        return json_encode([
            'openapi' => $version,
            'info' => ['title' => 'Planner', 'version' => '1'],
            'paths' => (object) $paths,
            'components' => ['schemas' => [
                'Id' => ['type' => 'string'],
                'Cycle' => ['$ref' => '#/components/schemas/Other'],
                'Other' => ['$ref' => '#/components/schemas/Cycle'],
            ]],
        ], JSON_THROW_ON_ERROR);
    }
}
