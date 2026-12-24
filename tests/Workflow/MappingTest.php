<?php

declare(strict_types=1);

namespace App\Tests\Workflow;

use App\Configuration\InvalidConfiguration;
use App\Gateway\ToolFailure;
use App\Workflow\Mapping;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verify literal JSON mappings and rejection of unsafe or ambiguous references. */
final class MappingTest extends TestCase
{
    /** Keep booleans, nulls, numeric indexes and strings that look like references intact. */
    public function testTypes(): void
    {
        $context = [
            'input' => (object) ['value' => ['{read.result.id}', false, null]],
            'read' => ['result' => (object) ['id' => 42]],
        ];
        $template = (object) [
            'items' => ['{input.value.0}', '{input.value.1}', '{input.value.2}', '{read.result.id}'],
            'nested' => (object) ['raw' => '{input}'],
        ];
        $mapped = (new Mapping())->resolve($template, $context);
        self::assertSame(['{read.result.id}', false, null, 42], $mapped->items);
        self::assertSame($context['input'], $mapped->nested->raw);
        self::assertSame('{input}', $template->nested->raw);
    }

    /** No implicit conversion, truthiness, or equality between absent values and null. */
    public function testConditions(): void
    {
        $rule = (object) ['value' => '{input.flag}', 'equals' => true];
        self::assertFalse(Mapping::matches($rule, ['input' => (object) ['flag' => 1]]));
        self::assertTrue(Mapping::matches($rule, ['input' => (object) ['flag' => true]]));
        $rule->equals = null;
        self::assertFalse(Mapping::matches($rule, ['input' => new \stdClass()]));
        self::assertTrue(Mapping::matches($rule, ['input' => (object) ['flag' => null]]));
    }

    /** Reject interpolation, invalid shapes, nested typos and forward references. */
    #[DataProvider('invalid')]
    public function testInvalidTemplate(mixed $value): void
    {
        $this->expectException(InvalidConfiguration::class);
        $definition = json_decode('{"name":"test","inputSchema":{"type":"object","additionalProperties":false,
          "properties":{"tags":{"type":"array","items":{"type":"string"}}}},"steps":[{"id":"read","tool":"up_test"}]}');
        $definition->output = $value;
        Mapping::check($definition);
    }

    /** @return iterable<array{mixed}> */
    public static function invalid(): iterable
    {
        yield ['{input.tags.key}'];
        yield ['{input.tags.0.key}'];
        yield ['{read.request}'];
        yield ['{unknown.result}'];
        yield ['prefix {read.result}'];
        yield ['{read.result} suffix'];
        yield ['{input.tags[0]}'];
        yield ['{read.result'];
        $deep = 'value';
        for ($i = 0; $i < 17; ++$i) {
            $deep = [$deep];
        }
        yield [$deep];
    }

    /** A small declaration can expand to a large result by repeating one reference. */
    #[DataProvider('payloads')]
    public function testRepeatedReferences(int $copies, bool $output): void
    {
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('workflow_payload_too_large');
        (new Mapping())->resolve(array_fill(0, $copies, '{input.value}'), [
            'input' => (object) ['value' => str_repeat('x', 140_000)],
        ], $output);
    }

    /** @return iterable<array{int, bool}> */
    public static function payloads(): iterable
    {
        yield 'argument' => [2, false];
        yield 'output' => [8, true];
    }
}
