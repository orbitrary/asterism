<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Discovery\OpenApi\Importer;
use App\Gateway\ToolFailure;
use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Yaml;

/** Generate portable YAML in memory. Never resolve a draft's environment, file paths or URLs. */
final class ConfigDraft
{
    private const FLAGS = Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP
        | Yaml::DUMP_EXCEPTION_ON_INVALID_TYPE | Yaml::DUMP_COMPACT_NESTED_MAPPING;

    /**
     * @return array{filename: string, path: string, yaml: string, review: string}
     * @throws ToolFailure with a public error code and no values from either profile
     */
    public static function generate(
        string $kind,
        \stdClass $definition,
        ?string $service,
        \stdClass $current,
        GatewayConfig $config,
    ): array {
        $profile = 'profile' === $kind;
        $document = self::document($kind, $definition, $service);
        try {
            $yaml = self::encode($document);
            $parsed = YamlDocument::parse($yaml, $profile ? null : 'fragment');
            if (json_encode($parsed) !== json_encode($document)) {
                throw new ToolFailure('lossy_yaml');
            }
            if ($profile) {
                self::profile($parsed);
            } else {
                self::fragment($parsed, clone $current, $config);
            }
        } catch (InvalidConfiguration | DumpException) {
            throw new ToolFailure('invalid_config_draft');
        }

        return self::artifact($kind, $definition, $service, $yaml);
    }

    /** Wrap only the supplied data. Service extensions must use the declared target ID. */
    private static function document(string $kind, \stdClass $definition, ?string $service): \stdClass
    {
        if (null === $service) {
            return match ($kind) {
                'profile' => $definition,
                'service' => (object) ['connections' => [$definition]],
                'tool' => (object) ['tools' => [$definition]],
                default => throw new ToolFailure('invalid_arguments'),
            };
        }
        if (!in_array($kind, ['alias', 'tool'], true) || ('alias' === $kind) !== isset($definition->alias_of)) {
            throw new ToolFailure('invalid_arguments');
        }

        return (object) ['service' => $service, 'tools' => [$definition]];
    }

    /** Keep recursion and the attachment size bounded even when the incoming object fits the HTTP limit. */
    private static function encode(\stdClass $document): string
    {
        $json = json_encode($document, depth: 40);
        if (false === $json || strlen($json) > 131072) {
            throw new ToolFailure('config_draft_too_large', 413);
        }
        if (preg_match('/"%env\(HTTP_[A-Z_0-9]*\)%"/', $json)) {
            throw new ToolFailure('invalid_config_draft');
        }
        $yaml = Yaml::dump($document, 16, 2, self::FLAGS);
        if (strlen($yaml) > 131072) {
            throw new ToolFailure('config_draft_too_large', 413);
        }

        return $yaml;
    }

    /** A complete profile must supply its own declarations, including local user IDs. */
    private static function profile(\stdClass $root): void
    {
        if (!(array) $root) {
            throw new ToolFailure('invalid_config_draft');
        }
        $nodes = [...($root->users ?? []), ...($root->help ?? []), ...($root->tools ?? [])];
        foreach ($root->connections ?? [] as $node) {
            $nodes[] = $node;
            array_push($nodes, ...($node->tools ?? []));
        }
        foreach ($nodes as $node) {
            if (isset($node->file)) {
                throw new ToolFailure('draft_includes_disabled');
            }
        }
        $ids = array_column($root->users ?? [], 'id');
        if (count($ids) !== count(array_unique($ids))) {
            throw new ToolFailure('invalid_config_draft');
        }
        ConnectionCompiler::compile($root);
    }

    /** Merge a private copy and check aliases against an already loaded local API contract when available. */
    private static function fragment(\stdClass $part, \stdClass $snapshot, GatewayConfig $config): void
    {
        Fragments::merge($snapshot, ['draft' => $part]);
        $connections = ConnectionCompiler::compile($snapshot);
        if (!isset($part->service)) {
            return;
        }
        $target = $config->connections[$part->service];
        if (null === $target->openApi?->contents) {
            return;
        }
        try {
            $tools = (new Importer())->parse($target->openApi->contents, $target->secrets());
            $connections[$part->service]->discovery->checkListing($tools, requireBoundTools: true);
            $name = $part->tools[0]->alias_of ?? $part->tools[0]->name ?? null;
            if (null !== $name && !isset($tools[$name]['inputSchema'])) {
                throw new ToolFailure('invalid_config_draft');
            }
        } catch (ToolFailure) {
            throw new ToolFailure('invalid_config_draft');
        }
    }

    /** @return array{filename: string, path: string, yaml: string, review: string} Suggested relative paths only. */
    private static function artifact(string $kind, \stdClass $definition, ?string $service, string $yaml): array
    {
        $profile = 'profile' === $kind;
        $key = match ($kind) {
            'profile' => 'asterism',
            'service' => 'service-' . $definition->id,
            default => $kind . '-' . ($service ?? $definition->prefix) . '-' . ($definition->name ?? 'pattern'),
        };
        $filename = preg_replace('/\.{2,}/', '-', $key) . '-' . substr(hash('sha256', $yaml), 0, 10) . '.yaml';
        $review = 'Draft only. Review permissions, destinations and environment references.'
            . ' Validate the proposed installation with php bin/console asterism:validate before deployment.';

        return [
            'filename' => $filename,
            'path' => 'config/' . ($profile ? 'asterism' : Fragments::DIRECTORY) . '/' . $filename,
            'yaml' => $yaml,
            'review' => $review . ($profile
                ? ' This is a separate profile. Select it with ASTERISM_CONFIG after review.'
                : ' The first selector on a discovered service restricts it to the selected names.'),
        ];
    }
}
