<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Gateway\ToolFailure;

/** A single response format for model gateways that support strict Chat Completions functions. */
final class InlineAdvice
{
    private const NAME = 'asterism_advice';

    /**
     * Declare only the return value. The model receives no execution parameters or upstream functions.
     *
     * @return array{
     *     tools: list<array{type: 'function', function: array<string, mixed>}>,
     *     tool_choice: array{type: 'function', function: array{name: string}},
     *     parallel_tool_calls: false
     * }
     */
    public static function options(): array
    {
        $function = [
            'name' => self::NAME,
            'description' => 'Return your advice and the exact names of relevant tools from the supplied catalog.',
            'strict' => true,
            'parameters' => [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['answer', 'recommendations'],
                'properties' => [
                    'answer' => ['type' => 'string', 'description' => 'Your response in the language of the question.'],
                    'recommendations' => ['type' => 'array', 'maxItems' => 5, 'items' => ['type' => 'string']],
                ],
            ],
        ];

        return [
            'tools' => [['type' => 'function', 'function' => $function]],
            'tool_choice' => ['type' => 'function', 'function' => ['name' => self::NAME]],
            'parallel_tool_calls' => false,
        ];
    }

    /** Consume a single completed result as data. No function is dispatched and no follow-up request is sent. */
    public static function arguments(#[\SensitiveParameter] \stdClass $message): string
    {
        $calls = $message->tool_calls ?? null;
        if (
            !is_array($calls) || 1 !== count($calls) || 'function' !== ($calls[0]->type ?? null)
            || self::NAME !== ($calls[0]->function->name ?? null) || !is_string($calls[0]->function->arguments ?? null)
            || !in_array($message->content ?? null, [null, ''], true)
        ) {
            throw new ToolFailure('invalid_assistant_response', 502);
        }
        $arguments = $calls[0]->function->arguments;
        $data = json_decode($arguments, depth: 8, flags: JSON_THROW_ON_ERROR);
        if (
            !$data instanceof \stdClass || 2 !== count((array) $data)
            || !is_string($data->answer ?? null) || !preg_match('/[^\s\p{C}]/u', $data->answer)
            || !is_array($data->recommendations ?? null) || count($data->recommendations) > 5
            || array_filter($data->recommendations, 'is_string') !== $data->recommendations
        ) {
            throw new ToolFailure('invalid_assistant_response', 502);
        }

        return $arguments;
    }
}
