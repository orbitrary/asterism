<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Access\Decision;
use App\Catalog\Catalog;
use App\Catalog\Entry;
use App\Version;

/**
 * Present the same authorized operations to OpenAPI clients and service help.
 *
 * @phpstan-import-type ToolDescription from Entry
 * @phpstan-type Document array{
 *     openapi: string, info: array{title: string, version: string}, security: list<array{bearer: list<string>}>,
 *     components: array{securitySchemes: array<string, array<string, string>>, ...<string, mixed>},
 *     paths: \stdClass,
 *     x-held-tools: list<ToolDescription>, x-unavailable: \stdClass,
 *     x-credential-actions?: \stdClass
 * }
 */
final class OpenApi
{
    /**
     * Compact discovery uses the same local publication list as MCP. Service help always lists direct calls.
     *
     * @return Document
     */
    public static function document(Catalog $catalog, ?string $service = null, bool $compact = false): array
    {
        $paths = [];
        $enabled = $catalog->confirmation->enabled;
        if (null === $service) {
            foreach (Definitions::all($catalog) as $tool) {
                $paths['/api/' . $tool->name] = self::path(
                    $tool->name,
                    $tool->description,
                    $tool->inputSchema,
                    $enabled,
                    output: $tool->outputSchema
                );
            }
        }

        $held = [];
        $entries = $compact && null === $service ? $catalog->published() : $catalog->entries($service);
        foreach ($entries as $entry) {
            if (!$entry->access->callable()) {
                $held[] = $entry->describe();
                continue;
            }
            $tool = $entry->operation;
            $paths['/api/tools/' . $tool->name] = self::path(
                $tool->name,
                $tool->description,
                $tool->schema,
                $enabled,
                null !== $tool->workflow,
                confirm: Decision::Confirm === $entry->access
            );
        }

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Asterism', 'version' => Version::current()],
            'security' => [['bearer' => []]],
            'components' => self::components($enabled),
            'paths' => (object) $paths,
            'x-held-tools' => $held,
            'x-unavailable' => (object) $catalog->failures(),
        ] + ($catalog->credentialActions ? ['x-credential-actions' => (object) $catalog->credentialActions] : []);
    }

    /**
     * All gateway HTTP calls use JSON bodies, including mapped upstream GETs.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed>|null $output
     * @return array{post: array<string, mixed>}
     */
    private static function path(
        string $name,
        string $description,
        array $schema,
        bool $enabled,
        bool $workflow = false,
        ?array $output = null,
        bool $confirm = false,
    ): array {
        $success = $output ?? ['type' => 'object'];
        if ($workflow) {
            $success['properties'] = ['result' => new \stdClass()] + self::progress();
            $success['required'] = ['result', 'completed', 'skipped'];
        }
        $responses = [
            '200' => ['description' => 'Operation result', 'content' => ['application/json' => ['schema' => $success]]],
            'default' => ['description' => 'Request failed'],
        ];
        $mayRunWorkflow = $workflow || 'call' === $name;
        if ($enabled && ($confirm || $mayRunWorkflow)) {
            $responses['403'] = ['$ref' => '#/components/responses/Forbidden'];
        }
        if ($mayRunWorkflow) {
            $responses['424'] = self::workflowFailure($enabled);
        }

        return ['post' => [
            'operationId' => $name,
            'description' => $description,
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]],
            'responses' => $responses,
        ] + ($confirm ? ['x-confirmation-required' => true] : [])];
    }

    /** @return array{securitySchemes: array<string, array<string, string>>, ...<string, mixed>} */
    private static function components(bool $enabled): array
    {
        $components = ['securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']]];
        if (!$enabled) {
            return $components;
        }
        $fields = array_fill_keys(['id', 'code', 'service', 'tool', 'message'], ['type' => 'string']);
        $fields['url'] = ['type' => 'string', 'format' => 'uri'];
        $fields['expires_in'] = ['type' => 'integer'];
        $components['schemas']['Confirmation'] = [
            'type' => 'object', 'properties' => $fields, 'required' => array_keys($fields),
        ];
        $components['responses']['Forbidden'] = self::forbidden();

        return $components;
    }

    /** @return array<string, mixed> Shared 403 response for challenges, refusals and other access failures. */
    private static function forbidden(): array
    {
        $schema = [
            'type' => 'object',
            'required' => ['error'],
            'properties' => [
                'error' => ['type' => 'string'],
                'confirmation' => ['$ref' => '#/components/schemas/Confirmation'],
            ],
            'oneOf' => [
                ['properties' => ['error' => ['enum' => ['confirmation_required']]], 'required' => ['confirmation']],
                ['properties' => ['error' => ['enum' => ['confirmation_denied']]]],
                ['properties' => ['error' => ['not' => ['enum' => ['confirmation_required', 'confirmation_denied']]]]],
            ],
        ];

        return [
            'description' => 'If confirmation is required, direct the user to the browser. Respect a refusal.',
            'content' => ['application/json' => ['schema' => $schema]],
        ];
    }

    /**
     * Progress exposes local step IDs only.
     *
     * @return array<string, array{type: string, items: array{type: string}}>
     */
    private static function progress(): array
    {
        $ids = ['type' => 'array', 'items' => ['type' => 'string']];

        return ['completed' => $ids, 'skipped' => $ids];
    }

    /**
     * Warn HTTP clients that repeating a failed workflow may duplicate writes.
     *
     * @return array{description: string, content: array<string, array{schema: array<string, mixed>}>}
     */
    private static function workflowFailure(bool $enabled): array
    {
        $properties = self::progress() + [
            'error' => ['type' => 'string', 'enum' => ['workflow_failed']],
            'cause' => ['type' => 'string'],
            'failed_step' => ['type' => 'string', 'nullable' => true],
            'retryable' => ['type' => 'boolean', 'enum' => [false]],
            'nested' => ['type' => 'object'],
            'credential_action' => [
                'type' => 'object',
                'description' => 'Setup through the user tool. Do not replay completed steps.',
            ],
        ];

        if ($enabled) {
            $properties['confirmation'] = ['$ref' => '#/components/schemas/Confirmation'];
        }

        return [
            'description' => 'Workflow stopped. Check prior effects before retrying.',
            'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => $properties]]],
        ];
    }
}
