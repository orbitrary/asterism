<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Catalog\ArgumentBinding;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Binding must narrow the caller's schema without altering the cached contract. */
final class ArgumentBindingTest extends TestCase
{
    /** MCP may supply associative arrays. Keep literal dots in field names and preserve scalar types. */
    public function testNestedArguments(): void
    {
        $schema = self::schema();
        $original = serialize($schema);
        $fixed = (object) ['scope' => 8, 'body' => (object) ['enabled' => false]];
        $binding = new ArgumentBinding($schema, $fixed, ['/body/dry.run', '/body/count']);
        self::assertSame(['body'], $binding->schema['required']);
        $body = $binding->schema['properties']->body;
        self::assertFalse($body->additionalProperties);
        self::assertSame(['count'], $body->required);
        self::assertSame(1, $body->minProperties);
        self::assertSame(2, $body->maxProperties);
        self::assertSame(['dry.run', 'count'], array_keys((array) $body->properties));
        self::assertSame($original, serialize($schema));
        $caller = (object) ['body' => (object) ['count' => 0]];
        $complete = $binding->apply($caller);
        self::assertSame(8, $complete->scope);
        self::assertSame(0, $complete->body->count);
        self::assertFalse($complete->body->enabled);
        self::assertObjectNotHasProperty('enabled', $caller->body);
        self::assertObjectNotHasProperty('count', $fixed->body);
    }

    /** The caller can send an empty object when the operator supplies every required field. */
    public function testFullyBound(): void
    {
        $fixed = (object) ['scope' => 8, 'body' => (object) ['enabled' => false, 'count' => 1]];
        $binding = new ArgumentBinding(self::schema(), $fixed, []);
        self::assertArrayNotHasKey('required', $binding->schema);
        self::assertFalse($binding->schema['additionalProperties']);
        self::assertEquals(new \stdClass(), $binding->schema['properties']);
        self::assertEquals($fixed, $binding->apply(new \stdClass()));
    }

    /** Fixed values count toward the same request budget as user data. */
    public function testCombinedLimit(): void
    {
        $binding = new ArgumentBinding(
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']]],
            (object) ['a' => str_repeat('a', 150000)],
            ['/b']
        );
        $this->expectExceptionMessage('request_too_large');
        $binding->apply((object) ['b' => str_repeat('b', 150000)]);
    }

    /** Reject a sibling whose presence would change how optional shared objects count toward the limit. */
    public function testAmbiguousObjectMaximum(): void
    {
        $schema = self::schema();
        $schema['maxProperties'] = 2;
        $schema['properties']['extra'] = ['type' => 'string'];
        $fixed = (object) ['scope' => 1, 'body' => (object) ['count' => 1, 'enabled' => false]];
        $this->expectExceptionMessage('invalid_argument_binding');
        new ArgumentBinding($schema, $fixed, ['/body/dry.run', '/extra']);
    }

    /** The authoritative schema also applies to the merged payload. */
    public function testInvalidCompleteRequest(): void
    {
        $binding = new ArgumentBinding(
            self::schema(),
            (object) ['scope' => 8, 'body' => (object) ['enabled' => true]],
            ['/body/count']
        );
        $this->expectExceptionMessage('invalid_arguments');
        $binding->apply((object) ['body' => (object) ['count' => -5]]);
    }

    /**
     * @param list<string> $expose
     */
    #[DataProvider('invalid')]
    public function testInvalidBindings(\stdClass $fixed, array $expose): void
    {
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('invalid_argument_binding');
        new ArgumentBinding(self::schema(), $fixed, $expose);
    }

    /** @return iterable<string, array{\stdClass, list<string>}> */
    public static function invalid(): iterable
    {
        $fixed = (object) ['scope' => 8, 'body' => (object) ['enabled' => false]];
        yield 'missing required' => [$fixed, []];
        yield 'unknown nested literal' => [(object) [
            'scope' => 8, 'body' => (object) ['enabled' => false, 'count' => 2, 'typo' => true],
        ], []];
        yield 'unknown fixed' => [(object) ['extra' => 8, 'scope' => 8], ['/body/count', '/body/enabled']];
        yield 'unknown public' => [$fixed, ['/body/count', '/extra']];
        yield 'leaf overlap' => [$fixed, ['/scope', '/body/count']];
        yield 'parent overlap' => [$fixed, ['/body']];
        yield 'subtree overlap' => [$fixed, ['/body/count', '/body/enabled']];
        yield 'nested under scalar' => [$fixed, ['/body/count', '/scope/name']];
        yield 'overlapping exposure' => [$fixed, ['/body/count', '/body']];
        yield 'unsafe object' => [(object) ['scope' => 1], ['/body']];
        yield 'wrong constant' => [(object) ['scope' => '8'], ['/body/count', '/body/enabled']];
        yield 'invalid bound' => [(object) ['scope' => 0], ['/body/count', '/body/enabled']];
        yield 'bad type' => [(object) ['scope' => 8, 'body' => 'invalid'], ['/body/count']];
        yield 'null' => [(object) ['scope' => 8, 'body' => null], ['/body/count']];
    }

    /** @return array<string, mixed> Open maps must become closed for caller input. */
    private static function schema(): array
    {
        return [
            'type' => 'object', 'required' => ['scope', 'body'],
            'properties' => [
                'scope' => ['type' => 'integer', 'minimum' => 1],
                'body' => [
                    'type' => 'object', 'required' => ['count', 'enabled'], 'minProperties' => 2, 'maxProperties' => 3,
                    'properties' => [
                        'enabled' => ['type' => 'boolean'],
                        'count' => ['type' => 'integer', 'minimum' => 0],
                        'dry.run' => ['type' => 'boolean'],
                        'other' => ['type' => 'integer'],
                    ],
                ],
            ],
        ];
    }
}
