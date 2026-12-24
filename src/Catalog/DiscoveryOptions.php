<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Configuration\InvalidConfiguration;
use App\Gateway\ToolFailure;

/** Selection rules are applied after loading the raw catalog, including cache hits. */
final readonly class DiscoveryOptions
{
    /** @var array<string, Policy> */
    private array $selectors;
    /** @var array<string, list<string>> Alias names grouped by upstream name. */
    private array $byTarget;
    /** @var array<string, Policy> Only wildcard rules require a scan for each upstream name. */
    private array $patterns;

    /**
     * @param array<string, Policy> $selectors Exact names or simple glob patterns.
     * @param array<string, array{fixed: \stdClass, expose: list<string>}> $bindings Only exact names can bind inputs.
     * @param array<string, array{target: string, description: string}> $aliases
     */
    public function __construct(
        public int $minutes,
        public bool $shared,
        array $selectors,
        private array $bindings = [],
        private array $aliases = [],
    ) {
        $this->patterns = array_filter(
            $selectors,
            static fn ($name) => false !== strpbrk((string) $name, '*?'),
            ARRAY_FILTER_USE_KEY
        );
        $byTarget = [];
        foreach ($aliases as $name => $alias) {
            $target = $alias['target'];
            if (isset($aliases[$target]) || isset($bindings[$target])) {
                throw new InvalidConfiguration('Aliases cannot target another alias or a bound selector.');
            }
            try {
                $rule = $this->match($target, $selectors[$target] ?? null);
            } catch (ToolFailure) {
                throw new InvalidConfiguration('Ambiguous selector for alias target.');
            }
            if ($rule) {
                $selectors[$name] = $selectors[$name]->withTarget($rule);
            }
            $byTarget[$target][] = (string) $name;
        }
        $this->byTarget = $byTarget;
        $this->selectors = $selectors;
    }

    /** Reject repeated selectors before any network request. */
    public static function fromConfig(\stdClass $node): self
    {
        $selectors = $bindings = $aliases = [];
        foreach ($node->tools ?? [] as $tool) {
            $pattern = $tool->name ?? $tool->match;
            if (isset($selectors[$pattern])) {
                throw new InvalidConfiguration("Duplicate selector for $node->id.");
            }
            $selectors[$pattern] = Policy::fromConfig($tool);
            if (isset($tool->alias_of)) {
                $aliases[$pattern] = ['target' => $tool->alias_of, 'description' => $tool->description];
            }
            if (isset($tool->fixed)) {
                $bindings[$pattern] = ['fixed' => $tool->fixed, 'expose' => $tool->expose ?? []];
            }
        }

        return new self(
            (int) ($node->discovery->interval ?? 60),
            'shared' === ($node->discovery->scope ?? 'personal'),
            $selectors,
            $bindings,
            $aliases,
        );
    }

    /**
     * Compile against this listing's contract. A new selector takes effect even on a cache hit.
     *
     * @param array<string, mixed> $schema
     */
    public function binding(string $name, array $schema): ?ArgumentBinding
    {
        $rule = $this->bindings[$name] ?? null;

        return $rule ? new ArgumentBinding($schema, $rule['fixed'], $rule['expose']) : null;
    }

    /** Skip the remote request if no selector can disclose any operation. */
    public function visible(Principal $caller, Policy $service, Decision $default): bool
    {
        foreach ($this->selectors ?: [new Policy()] as $rule) {
            if ($service->decide($caller, $default, $rule)->visible()) {
                return true;
            }
        }

        return false;
    }

    /** @return array<array-key, string> Exact local selectors and their expected upstream names. */
    public function declaredTargets(): array
    {
        $targets = [];
        foreach (array_diff_key($this->selectors, $this->patterns) as $name => $rule) {
            $targets[$name] = $this->aliases[$name]['target'] ?? (string) $name;
        }

        return $targets;
    }

    /** Without a visible catalog, only explicit, unambiguous declarations establish a known name. */
    public function declared(string $name): ?Policy
    {
        if (!isset($this->selectors[$name])) {
            return null;
        }
        try {
            return $this->select($name);
        } catch (ToolFailure) {
            return null;
        }
    }

    /**
     * Validate bindings and overlaps before publication. Personal listings can omit tools for some callers.
     *
     * @param array<array-key, array{name: string, ...}> $tools
     */
    public function checkListing(array $tools, bool $requireBoundTools = false): void
    {
        foreach ($this->aliases as $name => $alias) {
            if (isset($tools[$name])) {
                throw new ToolFailure('ambiguous_tool_selection', 503);
            }
            if ($requireBoundTools && !isset($tools[$alias['target']]['inputSchema'])) {
                throw new ToolFailure('invalid_alias_target', 503);
            }
        }
        foreach (array_keys($this->bindings) as $name) {
            $target = $this->aliases[$name]['target'] ?? $name;
            if (isset($tools[$target]['inputSchema'])) {
                $this->binding((string) $name, $tools[$target]['inputSchema']);
            } elseif ($requireBoundTools) {
                throw new ToolFailure('invalid_argument_binding', 503);
            }
        }
        if (!$this->patterns || count($this->selectors) < 2) {
            return;
        }
        foreach ($tools as $tool) {
            $this->select($tool['name']);
        }
    }

    /** @return array<array-key, Policy> All local names for one listing item, including alias-only selections. */
    public function selectedNames(string $upstream): array
    {
        if (isset($this->aliases[$upstream])) {
            throw new ToolFailure('ambiguous_tool_selection', 503);
        }
        $direct = $this->select($upstream);
        $names = $direct ? [$upstream => $direct] : [];
        foreach ($this->byTarget[$upstream] ?? [] as $name) {
            $names[$name] = $this->selectors[$name];
        }

        return $names;
    }

    /** Alias descriptions replace all upstream text for that name. */
    public function description(string $name, string $fallback): string
    {
        return $this->aliases[$name]['description'] ?? $fallback;
    }

    /** Match local aliases exactly. Globs select upstream names only. */
    public function select(string $name): ?Policy
    {
        if (!$this->selectors) {
            return new Policy();
        }

        $exact = isset($this->patterns[$name]) ? null : ($this->selectors[$name] ?? null);

        return isset($this->aliases[$name]) ? $exact : $this->match($name, $exact);
    }

    /** Never resolve overlapping patterns by choosing the more permissive one. */
    private function match(string $name, ?Policy $selected): ?Policy
    {
        foreach ($this->patterns as $pattern => $rule) {
            if (!fnmatch((string) $pattern, $name)) {
                continue;
            }
            if (null !== $selected) {
                throw new ToolFailure('ambiguous_tool_selection', 503);
            }
            $selected = $rule;
        }

        return $selected;
    }
}
