<?php

declare(strict_types=1);

namespace App\Admin;

use Symfony\Component\HttpFoundation\Request;

/** Render invalid fields in the current response only. Never include secret inputs, uploads or an auth plan. */
final class EditorDraft
{
    /** @return array<string,mixed> Keep raw JSON and step order intact until the user can correct them. */
    public static function read(#[\SensitiveParameter] Request $request): array
    {
        $fields = $request->request->all();
        $draft = self::strings($fields, [
            'id', 'type', 'name', 'server', 'specs', 'scope', 'authentication', 'header', 'discovery',
            'tools', 'permit', 'deny', 'access', 'prefix', 'connection', 'path', 'method', 'description',
            'schema', 'output',
        ]);
        if (is_array($fields['steps'] ?? null)) {
            foreach (array_slice($fields['steps'], 0, 16) as $step) {
                if (is_array($step)) {
                    $draft['steps'][] = self::strings($step, ['id', 'tool', 'when', 'arguments']);
                }
            }
        }

        return $draft;
    }

    /**
     * @param array<string,mixed> $fields
     * @param list<string> $names
     * @return array<string,string>
     */
    private static function strings(#[\SensitiveParameter] array $fields, array $names): array
    {
        return array_filter(array_intersect_key($fields, array_flip($names)), 'is_string');
    }
}
