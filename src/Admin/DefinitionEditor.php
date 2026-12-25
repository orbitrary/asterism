<?php

declare(strict_types=1);

namespace App\Admin;

use App\Access\Decision;
use App\Catalog\DiscoveryOptions;
use App\Configuration\ConfigLoader;
use App\Credentials\ServiceSecrets;

/** Modify unresolved declarations in memory. All edits pass through the same complete validation. */
final readonly class DefinitionEditor
{
    public const ACTIONS = [
        'definitions.replace' => ['definition', 'revision'],
        'definitions.adopt' => ['revision'],
        'connections.save' => ['definition', 'specification', 'credential', 'edit', 'revision'],
        'connections.delete' => ['connection', 'revision'],
        'tools.save' => ['definition', 'connection', 'edit', 'revision'],
        'tools.delete' => ['name', 'connection', 'prefix', 'revision'],
        'permissions.set' => ['access', 'name', 'connection', 'prefix', 'select', 'revision'],
    ];

    public function __construct(
        private ConfigLoader $loader,
        private DefinitionSync $sync,
        private ServiceSecrets $secrets,
    ) {
    }

    /** Return the revision that was actually committed. */
    public function edit(string $action, \stdClass $input): string
    {
        return $this->sync->change(fn (\stdClass $doc) => match ($action) {
            'definitions.replace' => $input->definition ?? throw new \DomainException('invalid_definition'),
            'definitions.adopt' => $this->loader->definitions(true),
            'connections.save', 'connections.delete' => $this->connection(
                $doc,
                $input,
                'connections.delete' === $action,
            ),
            'tools.save', 'tools.delete' => self::tool($doc, $input, 'tools.delete' === $action),
            'permissions.set' => self::permission($doc, $input),
            default => throw new \DomainException('invalid_definition'),
        }, $input->revision ?? null);
    }

    /** Keep uploaded content separate from the path field, and never trust the upload filename. */
    private function connection(\stdClass $doc, \stdClass $input, bool $delete): \stdClass
    {
        $node = $input->definition ?? null;
        $id = ($delete ? $input->connection ?? null : $node->id ?? null)
            ?? throw new \DomainException('invalid_definition');
        if (
            !is_string($id) || (isset($node->discovery) && !$node->discovery instanceof \stdClass)
            || (isset($node->auth) && !$node->auth instanceof \stdClass)
        ) {
            throw new \DomainException('invalid_definition');
        }
        $index = array_search($id, array_column($doc->connections, 'id'), true);
        if ($delete) {
            if (false === $index) {
                throw new \DomainException('invalid_definition');
            }
            array_splice($doc->connections, $index, 1);
            unset($doc->specifications->$id);

            return $doc;
        }
        self::guard($input, $node, false === $index ? null : $doc->connections[$index], $id);
        if (isset($input->credential)) {
            $this->secrets->replace($node, $input->credential);
        }
        if (property_exists($input, 'specification')) {
            unset($doc->specifications->$id);
            if (null !== $input->specification) {
                $doc->specifications->$id = $input->specification;
                unset($node->specs);
            }
        }
        if (isset($node->specs) && str_starts_with($node->specs, 'https://')) {
            $base = rtrim($node->server ?? '', '/');
            if (!$base || !str_starts_with($node->specs, $base . '/')) {
                throw new \DomainException('invalid_definition');
            }
            $node->specs = substr($node->specs, strlen($base));
        }
        if (false === $index) {
            $node->tools ??= [];
            if (in_array($node->type ?? '', ['mcp', 'openapi'], true)) {
                $node->discovery ??= new \stdClass();
                $providers = array_column($node->auth->providers ?? [], 'type');
                $node->discovery->scope ??= array_diff($providers, ['service']) ? 'personal' : 'shared';
            }
            $doc->connections[] = $node;
        } else {
            $node->tools ??= $doc->connections[$index]->tools;
            $doc->connections[$index] = $node;
        }

        return $doc;
    }

    /** Resolve immutable service IDs rather than relying on a positional index supplied by a form. */
    public static function service(\stdClass $doc, string $id): \stdClass
    {
        foreach ($doc->connections as $node) {
            if ($node->id === $id) {
                return $node;
            }
        }

        throw new \DomainException('invalid_definition');
    }

    /** An omitted connection selects published workflows. Their prefix is part of their identity. */
    private static function tool(\stdClass $doc, \stdClass $input, bool $delete): \stdClass
    {
        $parent = isset($input->connection) ? self::service($doc, $input->connection) : $doc;
        $node = $delete ? $input : ($input->definition ?? throw new \DomainException('invalid_definition'));
        if (!isset($node->name)) {
            throw new \DomainException('invalid_definition');
        }
        foreach ($parent->tools as $index => $tool) {
            if (($tool->name ?? null) === $node->name && ($tool->prefix ?? null) === ($node->prefix ?? null)) {
                if ($delete) {
                    array_splice($parent->tools, $index, 1);
                } else {
                    $qualified = ($parent->prefix ?? $tool->prefix ?? '') . '_' . $tool->name;
                    self::guard($input, $node, $tool, $qualified);
                    $parent->tools[$index] = $node;
                }

                return $doc;
            }
        }
        if ($delete) {
            throw new \DomainException('invalid_definition');
        }
        self::guard($input, $node, null, '');
        $parent->tools[] = $node;

        return $doc;
    }

    /** Distinguish creation from editing. An unchanged control must preserve the installed rule semantics. */
    private static function guard(\stdClass $input, \stdClass $node, ?\stdClass $original, string $name): void
    {
        if (!isset($input->edit)) {
            return;
        }
        if ('' === $input->edit && $original) {
            throw new \DomainException('already_exists');
        }
        if ('' !== $input->edit && (!$original || $name !== $input->edit)) {
            throw new \DomainException('conflict');
        }
        $level = $original->access ?? $original->state ?? $original->policy ?? 'inherit';
        if ($original && ($node->access ?? 'inherit') === $level) {
            foreach (['access', 'state', 'policy'] as $key) {
                unset($node->$key);
                if (isset($original->$key)) {
                    $node->$key = $original->$key;
                }
            }
        }
    }

    /** Preserve permit/deny groups, wildcard selections and fixed argument bindings. */
    private static function permission(\stdClass $doc, \stdClass $input): \stdClass
    {
        $parent = isset($input->connection) ? self::service($doc, $input->connection) : $doc;
        $level = $input->access ?? '';
        if (
            ('inherit' !== $level && !Decision::tryFrom($level))
            || (!isset($input->name) && (isset($input->select) || $parent === $doc))
        ) {
            throw new \DomainException('invalid_definition');
        }
        if (!isset($input->name) && $parent !== $doc) {
            self::level($parent, $level);

            return $doc;
        }
        if (in_array($parent->type ?? '', ['mcp', 'openapi'], true)) {
            $name = $input->name;
            if (null === DiscoveryOptions::fromConfig($parent)->select($name)) {
                if (true !== ($input->select ?? false)) {
                    throw new \DomainException('unselected');
                }
                $parent->tools[] = (object) ['name' => $name];
            }
            $parent->discovery ??= new \stdClass();
            $parent->discovery->access ??= new \stdClass();
            if ('inherit' === $level) {
                unset($parent->discovery->access->$name);
            } else {
                $parent->discovery->access->$name = $level;
            }

            return $doc;
        }
        foreach ($parent->tools as $tool) {
            if ($tool->name === ($input->name ?? '') && ($tool->prefix ?? null) === ($input->prefix ?? null)) {
                self::level($tool, $level);

                return $doc;
            }
        }

        throw new \DomainException('invalid_definition');
    }

    /** Direct edits replace a previous state or fallback without changing group membership requirements. */
    private static function level(\stdClass $node, string $level): void
    {
        unset($node->policy, $node->state, $node->access);
        if ('inherit' !== $level) {
            $node->access = $level;
        }
    }
}
