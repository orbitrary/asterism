<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Access\Policy;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Catalog\OpenApiSource;
use App\Catalog\Operation;
use App\Credentials\CredentialPlan;

/**
 * Check routes, selectors and workflows in both reviewed profiles and offline proposals.
 *
 * @phpstan-type Resolver \Closure(\stdClass): array{?CredentialPlan, ?string, ?OpenApiSource}
 */
final class ConnectionCompiler
{
    /**
     * @param Resolver|null $resolve Only the deployment loader may fetch secrets and read specifications.
     * @return array<string, Connection>
     */
    public static function compile(\stdClass $root, ?\Closure $resolve = null): array
    {
        $connections = $prefixes = [];
        foreach (self::services($root) as $node) {
            if (isset($connections[$node->id]) || isset($prefixes[$node->prefix])) {
                throw new InvalidConfiguration("Duplicate connection ID or prefix at $node->id.");
            }
            $connection = self::connection($node, $resolve);
            $connections[$node->id] = $connection;
            $prefixes[$node->prefix] = $connection;
        }

        WorkflowCompiler::checkGraph($prefixes);

        return $connections;
    }

    /**
     * Group published tools before checking IDs and prefixes against configured connections.
     *
     * @return iterable<\stdClass>
     */
    private static function services(\stdClass $root): iterable
    {
        yield from $root->connections ?? [];
        $published = [];
        foreach ($root->tools ?? [] as $tool) {
            $published[$tool->prefix][] = $tool;
        }
        foreach ($published as $prefix => $tools) {
            yield (object) [
                'id' => 'root-' . $prefix,
                'name' => "Published tools ($prefix)",
                'prefix' => (string) $prefix,
                'type' => 'virtual',
                'published' => true,
                'tools' => $tools,
            ];
        }
    }

    /** @param Resolver|null $resolve Leave credentials and specification contents unset during preview. */
    private static function connection(\stdClass $node, ?\Closure $resolve): Connection
    {
        $local = 'virtual' === $node->type;
        if (!$local && !filter_var($node->server, FILTER_VALIDATE_URL)) {
            throw new InvalidConfiguration("Invalid server for $node->id.");
        }
        [$auth, $token, $spec] = !$local && $resolve ? $resolve($node) : [null, null, null];
        $discovery = $local || 'http' === $node->type ? null : DiscoveryOptions::fromConfig($node);

        return new Connection(
            $node->id,
            $node->name,
            $node->prefix,
            $node->server ?? null,
            Policy::fromConfig($node),
            $discovery ? [] : self::declaredTools($node),
            $token,
            $discovery,
            $spec,
            $node->published ?? false,
            $auth,
        );
    }

    /** @return array<string, Operation> */
    private static function declaredTools(\stdClass $node): array
    {
        $tools = [];
        foreach ($node->tools as $tool) {
            $name = $node->prefix . '_' . $tool->name;
            if (isset($tools[$name])) {
                throw new InvalidConfiguration("Duplicate tool $name.");
            }
            $schema = $tool->inputSchema ?? (object) ['type' => 'object', 'additionalProperties' => false];
            $tools[$name] = new Operation(
                $name,
                $tool->description,
                (array) $schema,
                Policy::fromConfig($tool),
                $tool->name,
                $tool->method ?? null,
                $tool->path ?? null,
                workflow: isset($tool->steps) ? WorkflowCompiler::compile($tool) : null,
            );
        }

        return $tools;
    }
}
