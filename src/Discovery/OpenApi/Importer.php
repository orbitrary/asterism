<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Catalog\OpenApiSource;
use App\Credentials\CredentialPlan;
use App\Discovery\RemoteTools;
use App\Gateway\ToolFailure;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Read the supported operation subset from a bounded Swagger 2.0 or OpenAPI 3.0/3.1 document.
 *
 * @phpstan-import-type Listing from RemoteTools
 */
final class Importer
{
    private const METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];

    /**
     * Never follow document servers or external references.
     *
     * @param list<string>|string|null $secrets
     * @return Listing
     */
    public function parse(string $contents, #[\SensitiveParameter] array|string|null $secrets = null): array
    {
        if (strlen($contents) > OpenApiSource::MAX_BYTES) {
            throw new ToolFailure('specification_too_large', 503);
        }
        try {
            $document = $this->decode($contents);
            $builder = new OperationBuilder($document);
            $tools = new RemoteTools();
            foreach ($document->paths as $path => $item) {
                if (str_starts_with($path, 'x-')) {
                    continue;
                }
                if (!$item instanceof \stdClass || property_exists($item, '$ref')) {
                    throw new ToolFailure('unsupported_path_item', 503);
                }
                foreach (self::METHODS as $method) {
                    if (property_exists($item, $method)) {
                        $this->append($tools, $builder, $item, $method, $path, $secrets);
                    }
                }
            }

            return $tools->sorted();
        } catch (ParseException | \JsonException) {
            throw new ToolFailure('invalid_openapi', 503);
        }
    }

    /** Preserve object/list distinctions. YAML aliases and custom values are forbidden. */
    private function decode(string $contents): \stdClass
    {
        $document = $this->parseDocument(trim($contents));
        if (
            !$document instanceof \stdClass || !$this->supportedVersion($document)
            || !is_string($document->info->title ?? null) || !is_string($document->info->version ?? null)
            || !($document->paths ?? null) instanceof \stdClass || property_exists($document, 'jsonSchemaDialect')
        ) {
            throw new ToolFailure('invalid_openapi', 503);
        }

        return $document;
    }

    /** A flow-style YAML map may also start with a brace. Never retry a depth or encoding failure. */
    private function parseDocument(string $contents): mixed
    {
        if (str_starts_with($contents, '{')) {
            try {
                return json_decode($contents, depth: 64, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                if (JSON_ERROR_SYNTAX !== $error->getCode()) {
                    throw $error;
                }
            }
        }

        return Yaml::parse(
            $contents,
            Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_ALIAS | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE,
            64
        );
    }

    /** Reject mixed dialects, including explicit null markers. */
    private function supportedVersion(\stdClass $document): bool
    {
        if (property_exists($document, 'swagger')) {
            return '2.0' === $document->swagger && !property_exists($document, 'openapi');
        }

        return is_string($document->openapi ?? null) && preg_match('/\A3\.[01]\.[0-9]+\z/', $document->openapi);
    }

    /**
     * A missing operationId receives a deterministic name. Ambiguous names fail the listing.
     *
     * @param list<string>|string|null $secrets
     */
    private function append(
        RemoteTools $tools,
        OperationBuilder $builder,
        \stdClass $item,
        string $method,
        string $path,
        #[\SensitiveParameter] array|string|null $secrets,
    ): void {
        $operation = $item->$method;
        if (!$operation instanceof \stdClass) {
            throw new ToolFailure('invalid_operation', 503);
        }
        $name = property_exists($operation, 'operationId')
            ? $operation->operationId
            : trim($method . preg_replace('/[^a-zA-Z0-9]+/', '_', $path), '_');
        $name = $this->selector($name, $secrets);
        try {
            $definition = $builder->build($method, $path, $item, $operation);
        } catch (ToolFailure $error) {
            if ('discovery_limit' === $error->getMessage()) {
                throw $error;
            }
            $definition = ['error' => $error->getMessage()];
        }
        $tools->record($name, $definition, $secrets);
    }

    /**
     * Preserve legal IDs. Base the suffix on the full ID so that unrelated operations cannot shift a selector.
     *
     * @param list<string>|string|null $secrets
     */
    private function selector(mixed $id, #[\SensitiveParameter] array|string|null $secrets): string
    {
        if (!is_string($id) || '' === trim($id) || preg_match('/\p{Cc}/u', $id)) {
            throw new ToolFailure('invalid_operation_id', 503);
        }
        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}\z/', $id)) {
            return $id;
        }
        $json = json_encode($id, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (CredentialPlan::echoed($json, (array) $secrets)) {
            throw new ToolFailure('invalid_upstream_catalog', 503);
        }
        $slug = trim(preg_replace('/[^a-zA-Z0-9_.-]+/', '_', $id), '_.-');

        return substr('' === $slug ? 'operation' : $slug, 0, 46) . '_' . substr(hash('sha256', $id), 0, 16);
    }
}
