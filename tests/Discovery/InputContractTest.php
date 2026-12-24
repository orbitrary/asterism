<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Discovery\InputContract;
use App\Discovery\RemoteTools;
use App\Gateway\ToolFailure;
use Mcp\Schema\Tool;
use Opis\JsonSchema\CompliantValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Keep imported contracts safe to reuse for validation and OpenAPI publication. */
final class InputContractTest extends TestCase
{
    /** A nested MCP listing must preserve the types used when validating a call. */
    public function testNestedContract(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['issues'],
            'properties' => [
                'issues' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 4,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'label' => ['type' => 'string', 'enum' => ['new', 'open'], 'default' => 'new'],
                            'estimate' => ['type' => 'number', 'minimum' => 0, 'multipleOf' => 0.5],
                            'public' => ['type' => 'boolean', 'default' => false],
                        ],
                        'required' => ['label'],
                        'additionalProperties' => false,
                    ],
                ],
                'metadata' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
        ];

        $catalog = new RemoteTools();
        $catalog->add(new Tool('save', null, $schema, null, null), null);
        $saved = $catalog->sorted()['save']['inputSchema'];
        self::assertSame($schema, $saved);
        $contract = json_decode(json_encode($saved, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $validator = new CompliantValidator();
        self::assertTrue(
            $validator->validate((object) ['issues' => [(object) ['label' => 'new']]], $contract)->isValid(),
        );
        self::assertFalse($validator->validate((object) ['issues' => [(object) []]], $contract)->isValid());
        self::assertFalse(
            $validator->validate((object) ['issues' => [(object) ['label' => 'done']]], $contract)->isValid(),
        );
        self::assertFalse($validator->validate((object) ['issues' => []], $contract)->isValid());
    }

    /** Preserve recognized string formats through import and check enum members and defaults. */
    public function testStringFormats(): void
    {
        $properties = [];
        $examples = [
            'date' => '2025-03-01',
            'date-time' => '2025-03-01T10:00:00Z',
            'email' => 'alex@example.org',
            'uuid' => '5ae8a6eb-bedd-4530-9abe-d7ad2a0478e3',
            'ipv4' => '192.0.2.3',
            'ipv6' => '2001:db8::1',
        ];
        foreach ($examples as $name => $example) {
            $properties[$name] = ['type' => 'string', 'format' => $name, 'default' => $example];
        }
        $catalog = new RemoteTools();
        $catalog->add(new Tool('save', null, ['type' => 'object', 'properties' => $properties], null, null), null);
        self::assertSame($properties, $catalog->sorted()['save']['inputSchema']['properties']);
    }

    /**
     * Root values must stay within the gateway's object and size limits.
     *
     * @param array<string, mixed> $schema
     */
    #[DataProvider('invalidRoots')]
    public function testInvalidRoot(array $schema): void
    {
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('unsupported_upstream_schema');
        (new InputContract())->validate($schema);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidRoots(): iterable
    {
        yield 'non-object root' => [['type' => 'string']];
        yield 'untyped root' => [['properties' => new \stdClass()]];
        yield 'unexpected extension' => [['type' => 'object', '$ref' => '#/components/schemas/Item']];
        yield 'oversized schema' => [['type' => 'object', 'description' => str_repeat('x', 131072)]];
    }

    /**
     * Reject unsupported keywords at any depth before using the imported schema.
     *
     * @param array<string, mixed> $schema
     */
    #[DataProvider('invalidFields')]
    public function testInvalidField(array $schema): void
    {
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('unsupported_upstream_schema');
        (new InputContract())->validate([
            'type' => 'object',
            'properties' => (object) ['entries' => ['type' => 'array', 'items' => (object) $schema]],
        ]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidFields(): iterable
    {
        yield 'external reference' => [['type' => 'object', '$ref' => 'https://other.example.org/']];
        yield 'extension' => [['type' => 'string', '$filters' => []]];
        yield 'routing metadata' => [['type' => 'string', 'x-mcp-header' => 'X-User']];
        yield 'unknown format' => [['type' => 'string', 'format' => 'custom']];
        yield 'invalid date default' => [['type' => 'string', 'format' => 'date', 'default' => 'tomorrow']];
        yield 'pattern' => [['type' => 'string', 'pattern' => '.*']];
        yield 'type union' => [['type' => ['string', 'null']]];
        yield 'invalid enum type' => [['type' => 'integer', 'enum' => [1, 'two']]];
        yield 'duplicate enum value' => [['type' => 'integer', 'enum' => [1, 1]]];
        yield 'default outside range' => [['type' => 'integer', 'minimum' => 2, 'default' => 1]];
        yield 'default outside enum' => [['type' => 'string', 'enum' => ['a', 'b'], 'default' => 'c']];
        yield 'fractional integer default' => [['type' => 'integer', 'default' => 1.5]];
        yield 'too many required fields' => [['type' => 'object', 'maxProperties' => 0, 'required' => ['title']]];
        yield 'too few available fields' => [
            ['type' => 'object', 'minProperties' => 1, 'additionalProperties' => false],
        ];
        yield 'array without items' => [['type' => 'array']];
        yield 'negative item limit' => [['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => -1]];
        yield 'wrong keyword for type' => [['type' => 'string', 'minimum' => 1]];
        yield 'inverted bounds' => [['type' => 'integer', 'minimum' => 2, 'maximum' => 0]];
        yield 'undeclared required key' => [
            ['type' => 'object', 'additionalProperties' => false, 'required' => ['missing']],
        ];
        yield 'list as properties' => [['type' => 'object', 'properties' => []]];
        $deep = ['type' => 'string'];
        for ($i = 0; $i < 40; ++$i) {
            $deep = ['type' => 'array', 'items' => $deep];
        }
        yield 'excessive nesting' => [$deep];
        yield 'excessive enum values' => [['type' => 'integer', 'enum' => range(1, 1000)]];
    }
}
