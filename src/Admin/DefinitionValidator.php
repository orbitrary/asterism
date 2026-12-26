<?php

declare(strict_types=1);

namespace App\Admin;

use App\Configuration\ConfigLoader;
use App\Configuration\DefinitionStore;
use App\Configuration\GatewayConfig;
use App\Configuration\YamlDocument;
use App\Configuration\YamlFiles;
use App\Catalog\OpenApiSource;
use App\Discovery\OpenApi\Importer;

/** Validate a complete replacement offline, including mappings, workflows, aliases and local specifications. */
final readonly class DefinitionValidator
{
    public function __construct(
        private ConfigLoader $loader,
        private Importer $importer,
        private SharedListings $listings,
    ) {
    }

    /** A sync document cannot change accounts, global settings or the application's filesystem roots. */
    public function check(\stdClass $candidate): GatewayConfig
    {
        SharedListings::detach($candidate);
        if (
            array_diff(array_keys((array) $candidate), ['connections', 'tools', 'specifications'])
            || !isset($candidate->connections, $candidate->tools)
            || strlen(DefinitionStore::json($candidate)) > ExchangeFiles::MAX_BYTES
        ) {
            throw new \DomainException('invalid_definition');
        }
        $candidate->specifications ??= new \stdClass();
        $specs = $candidate->specifications;
        if (!$specs instanceof \stdClass) {
            throw new \DomainException('invalid_definition');
        }
        YamlDocument::validate((object) ['connections' => $candidate->connections, 'tools' => $candidate->tools]);
        $baseline = $this->loader->definitions(true);
        $installed = array_column($baseline->connections, null, 'id');
        $ids = [];
        foreach ($candidate->connections as $node) {
            if (isset($node->file)) {
                throw new \DomainException('invalid_definition');
            }
            $ids[$node->id] = true;
            $node->tools ??= [];
            $this->source($node, $installed[$node->id] ?? null, $specs);
        }
        if (array_diff_key((array) $specs, $ids)) {
            throw new \DomainException('invalid_definition');
        }
        foreach ([$candidate, ...$candidate->connections] as $node) {
            if (count($node->tools) > YamlFiles::MAX_ENTRIES) {
                throw new \DomainException('invalid_definition');
            }
            foreach ($node->tools as $tool) {
                if (isset($tool->file)) {
                    throw new \DomainException('invalid_definition');
                }
            }
        }
        $config = $this->loader->compile($candidate);
        foreach ($config->connections as $service) {
            if (null !== $service->openApi?->contents) {
                $listing = $this->importer->parse($service->openApi->contents, $service->secrets());
                $service->discovery->checkListing($listing, true);
            } elseif (null !== $listing = $this->listings->read($service)) {
                $service->discovery->checkListing($listing, true);
            }
        }

        return $config;
    }

    /** Prevent a proposed service from reading arbitrary environment variables or local configuration files. */
    private function source(\stdClass $node, ?\stdClass $installed, \stdClass $specs): void
    {
        if (property_exists($specs, $node->id)) {
            if (
                'openapi' !== $node->type || !is_string($specs->{$node->id}) || isset($node->specs)
                || strlen($specs->{$node->id}) > OpenApiSource::MAX_BYTES
            ) {
                throw new \DomainException('invalid_definition');
            }
        }
        if (
            isset($node->specs) && !str_starts_with($node->specs, '/')
            && $node->specs !== ($installed->specs ?? null)
        ) {
            throw new \DomainException('invalid_definition');
        }
        $secret = $node->auth->credentials ?? null;
        if (
            $secret && !preg_match('/^%env\(ASTERISM_UPSTREAM_[A-Z0-9_]+\)%$/D', $secret)
            && ($secret !== ($installed->auth->credentials ?? null) || $node->server !== $installed->server)
        ) {
            throw new \DomainException('invalid_definition');
        }
    }
}
