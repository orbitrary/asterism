<?php

declare(strict_types=1);

namespace App\Assistant;

/**
 * Preserve free-form advice. Only the structured recommendations reflect gateway policy.
 *
 * @phpstan-type OfferedTool array{name: string, access: string, reason?: string, ...}
 * @phpstan-type Suggestion array{tool: string, access: string, reason?: string}
 * @phpstan-type Advice array{answer: string, recommendations: list<Suggestion>, partial: bool}
 */
final class Recommendations
{
    /**
     * @param list<OfferedTool> $offered Only contracts that fit the actual outbound request.
     * @return Advice
     */
    public static function validate(
        #[\SensitiveParameter] string $content,
        array $offered,
        bool $partial,
        Disclosure $policy,
    ): array {
        $json = trim($content);
        if (preg_match('/\A```(?:json)?\s*(.*?)\s*```\z/is', $json, $block)) {
            $json = $block[1];
        }
        // Providers without function support may answer in plain text or Markdown.
        $reply = json_decode($json, depth: 16);
        $answer = is_string($reply->answer ?? null) && '' !== trim($reply->answer) ? $reply->answer : $content;
        $suggestions = $reply->recommendations ?? [];
        $result = [
            'answer' => $answer,
            'recommendations' => self::select(is_array($suggestions) ? $suggestions : [], $offered),
            'partial' => $partial,
        ];
        // Check both layers, including credentials hidden behind JSON escapes in the function arguments.
        $policy->check(
            json_encode([$content, $result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            true
        );

        return $result;
    }

    /**
     * Keep matching names once. Ignore model-supplied permissions, instructions and arguments.
     *
     * @param list<mixed> $suggestions Untrusted entries from the model response.
     * @param list<OfferedTool> $offered
     * @return list<Suggestion>
     */
    private static function select(array $suggestions, array $offered): array
    {
        $allowed = array_column($offered, null, 'name');
        $selected = [];
        foreach ($suggestions as $suggestion) {
            $name = $suggestion->tool ?? $suggestion;
            if (!is_string($name) || !isset($allowed[$name]) || isset($selected[$name])) {
                continue;
            }
            $tool = $allowed[$name];
            $selected[$name] = ['tool' => $name, 'access' => $tool['access']];
            if (isset($tool['reason'])) {
                $selected[$name]['reason'] = $tool['reason'];
            }
            if (5 === count($selected)) {
                break;
            }
        }

        return array_values($selected);
    }
}
