<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Access\Decision;
use App\Access\Principal;
use App\Assistant\Disclosure;
use App\Configuration\ConfirmationSettings;
use App\Configuration\GatewayConfig;
use App\Credentials\Resolver;
use App\Discovery\Discovery;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;

/**
 * Build a caller's view lazily. Listing services never contacts an upstream.
 *
 * @phpstan-import-type ToolDescription from Entry
 * @phpstan-import-type CredentialAction from ToolFailure
 * @phpstan-type ServiceDescription array{id: string, name: string, prefix: string}
 */
final class Catalog
{
    /** @var array<string, ServiceDescription> */
    public readonly array $services;
    /** @var list<string> */
    public readonly array $instructions;
    public readonly ?Disclosure $assistant;
    public readonly ConfirmationSettings $confirmation;
    /** @var array<string, array<string, Entry>> */
    private array $loaded = [];
    /** @var array<string, string> Errors encountered during a cross-service search. */
    private array $unavailable = [];
    /** @var array<string, CredentialAction> Setup actions for services that could not be searched. */
    public private(set) array $credentialActions = [];
    /** @var array<string, Connection> Credentials resolved for this request only. */
    private array $targets = [];

    public function __construct(
        public readonly Principal $caller,
        private readonly GatewayConfig $config,
        private readonly Discovery $discovery,
        private readonly ?Resolver $resolver = null,
    ) {
        $this->confirmation = $config->confirmation;
        $this->assistant = $config->assistant ? new Disclosure($config, $caller) : null;
        $services = [];
        foreach ($config->connections as $service) {
            if (in_array('connection:' . $service->id, $caller->blocked, true)) {
                continue;
            }
            $visible = $service->discovery?->visible($caller, $service->policy, $config->default)
                ?? (bool) $this->load($service);
            if ($visible) {
                $services[$service->id] = [
                    'id' => $service->id, 'name' => $service->name, 'prefix' => $service->prefix,
                ];
            } elseif ($service->discovery) {
                $this->assistant?->restricted($service, $caller, $config->default);
            }
        }
        $this->services = $services;
        $this->instructions = $config->help;
    }

    /** @return iterable<Entry> Explicit root tools, without probing upstream catalogs. */
    public function published(): iterable
    {
        foreach ($this->config->connections as $service) {
            if (!$service->published || !isset($this->services[$service->id])) {
                continue;
            }
            foreach ($this->load($service) as $entry) {
                if ($entry->access->callable()) {
                    yield $entry;
                }
            }
        }
    }

    /** Administrative visibility requires a separate group grant even on permissive installations. */
    public function canConfigure(): bool
    {
        return Decision::Permit === $this->config->authoring?->policy->decide($this->caller, Decision::Deny);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed> Read-only operator output, kept outside discovery and execution caches.
     */
    public function configure(array $args): array
    {
        if (!$this->canConfigure()) {
            throw new ToolFailure('unknown_tool', 404);
        }

        return $this->config->authoring->run($this->config, $this, $this->discovery, $args);
    }

    /** Retrieve only a connection that is already visible to this caller. */
    public function service(string $id): Connection
    {
        if (!isset($this->services[$id])) {
            throw new ToolFailure('unknown_service', 404);
        }

        return $this->config->connections[$id];
    }

    /** Return a visible personal destination without starting discovery or a token exchange. */
    public function personal(string $id): Connection
    {
        $service = $this->service($id);
        if (!$service->auth?->personal()) {
            throw new ToolFailure('personal_credentials_disabled', 403);
        }

        return $service;
    }

    /** Static profile keys have no browser owner in a managed installation. */
    public function canConfirm(): bool
    {
        return !$this->config->security->accounts || 'account' === $this->caller->issuer;
    }

    /** Use the same configured host for MCP origin checks and browser forms. */
    public function publicOrigin(): ?string
    {
        return $this->config->security->origin;
    }

    /** Use the same identity for remote discovery and execution. Static listings need no credentials. */
    public function target(Connection $service, ?Deadline $deadline = null): Connection
    {
        if (!$service->auth) {
            return $service;
        }
        if (!$this->resolver) {
            throw new ToolFailure('credentials_unavailable', 503);
        }

        return $this->targets[$service->id] ??= $this->resolver->resolve(
            $service,
            $this->caller,
            $this->config->security,
            $deadline,
        );
    }

    /** Provide the same answer for a missing tool and one that cannot be disclosed. */
    public function lookup(string $name, ?Deadline $deadline = null): Entry
    {
        [$prefix, $remoteName] = array_pad(explode('_', $name, 2), 2, '');
        foreach ($this->services as $service) {
            if ($prefix === $service['prefix']) {
                $target = $this->config->connections[$service['id']];
                if ($target->discovery) {
                    $rule = $target->discovery->select($remoteName);
                    if (
                        null === $rule
                        || !$target->policy->decide($this->caller, $this->config->default, $rule)->visible()
                    ) {
                        throw new ToolFailure('unknown_tool', 404);
                    }
                }
                $tools = $this->load($target, $deadline);

                return $tools[$name] ?? throw new ToolFailure('unknown_tool', 404);
            }
        }

        throw new ToolFailure('unknown_tool', 404);
    }

    /**
     * A single service reports errors directly. Cross-service requests keep healthy results.
     *
     * @return iterable<string, Entry>
     */
    public function entries(?string $service = null, ?Deadline $deadline = null): iterable
    {
        if (null !== $service) {
            yield from $this->load($this->service($service), $deadline);

            return;
        }

        $deadline = new Deadline(
            error: 'discovery_timeout',
            seconds: $this->config->discoveryTimeout,
            parent: $deadline
        );
        foreach ($this->services as $item) {
            // A spent network budget still permits cached and local results.
            try {
                yield from $this->load($this->config->connections[$item['id']], $deadline);
            } catch (ToolFailure $error) {
                if ($action = $error->credentialAction()) {
                    $this->credentialActions[$item['id']] = $action;
                }
                $this->unavailable[$item['id']] = $deadline->expired() && !$error->accessDenied && $error->status >= 500
                    ? 'discovery_timeout' : $error->getMessage();
            }
        }
    }

    /** @return array<string, string> */
    public function failures(): array
    {
        return $this->unavailable;
    }

    /**
     * Search only the visible catalog and return one page of safe projections.
     *
     * @param array{service?: string, search?: string, offset?: int|float, limit?: int|float, detail?: string} $options
     * @return array{
     *     total: int, items: list<ServiceDescription|ToolDescription>,
     *     unavailable?: \stdClass, credential_actions?: \stdClass
     * }
     */
    public function page(array $options): array
    {
        $service = $options['service'] ?? null;
        $search = $options['search'] ?? null;
        $offset = $options['offset'] ?? 0;
        $offset = $offset >= PHP_INT_MAX ? PHP_INT_MAX : (int) $offset;
        $limit = (int) ($options['limit'] ?? 25);
        if (null === $service && null === $search) {
            return [
                'total' => count($this->services),
                'items' => array_slice(array_values($this->services), $offset, $limit),
            ];
        }
        $items = [];
        $total = 0;
        foreach ($this->entries($service) as $entry) {
            $op = $entry->operation;
            if (null !== $search && false === mb_stripos($op->name . ' ' . $op->description, $search)) {
                continue;
            }
            if ($total++ >= $offset && count($items) < $limit) {
                $items[] = $entry->describe($options['detail'] ?? 'compact');
            }
        }

        return ['total' => $total, 'items' => $items, 'unavailable' => (object) $this->unavailable]
            + ($this->credentialActions ? ['credential_actions' => (object) $this->credentialActions] : []);
    }

    /** @return array<string, Entry> Cache permission decisions only for this request. */
    private function load(Connection $service, ?Deadline $deadline = null): array
    {
        if (isset($this->loaded[$service->id])) {
            return $this->loaded[$service->id];
        }
        if ($service->discovery && null === $service->openApi?->contents) {
            $service = $this->target($service, $deadline);
            $this->assistant?->protect(...$service->secrets());
        }
        $tools = $service->discovery
            ? $this->discovery->operations($service, $this->caller, deadline: $deadline)
            : $service->tools;
        $entries = [];
        foreach ($tools as $tool) {
            if (in_array('tool:' . $tool->name, $this->caller->blocked, true)) {
                continue;
            }
            $access = $service->policy->decide($this->caller, $this->config->default, $tool->policy);
            if ($access->visible()) {
                $entries[$tool->name] = new Entry($service, $tool, $access);
            } else {
                $this->assistant?->observe($tool->name, $access);
            }
        }

        return $this->loaded[$service->id] = $entries;
    }
}
