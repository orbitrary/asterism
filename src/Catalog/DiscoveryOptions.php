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
     * @param array<array-key,string> $levels Exact overrides preserve selection and group checks.
     * @param array<string, Policy> $selectors Exact names or simple glob patterns.
     * @param array<string, array{fixed: \stdClass, expose: list<string>}> $bindings Only exact names can bind inputs.
     * @param array<string, array{target: string, description: string}> $aliases
     * @param array<array-key,\stdClass> $overrides Additional exact group rules on an open or wildcard listing.
     */
    public function __construct(
        public int $minutes,
        array $selectors,
        private array $bindings = [],
        private array $aliases = [],
        public array $levels = [],
        private array $overrides = [],
    ) {
        $this->patterns = array_filter(
            $selectors,
            static fn ($name) => false !== strpbrk((string) $name, '*?'),
            ARRAY_FILTER_USE_KEY
        );
        if (array_intersect_key($overrides, array_diff_key($selectors, $this->patterns))) {
            throw new InvalidConfiguration('Set groups directly on an exact selector.');
        }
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
                $selected = $this->apply($target, $rule, !isset($selectors[$target]));
                $selectors[$name] = $selectors[$name]->withTarget($selected);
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
            $selectors,
            $bindings,
            $aliases,
            (array) ($node->discovery->access ?? []),
            (array) ($node->discovery->groups ?? []),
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

    /**
     * Return only the editable exact groups. A wildcard grant must not become an editable per-tool grant.
     *
     * @return array{permit:list<string>,deny:list<string>}
     */
    public function groups(string $name): array
    {
        $rule = $this->overrides[$name] ?? $this->selectors[$name] ?? null;

        return ['permit' => $rule->permit ?? [], 'deny' => $rule->deny ?? []];
    }

    /** Omit a service if no selection can disclose an operation. */
    public function visible(Principal $caller, Policy $service, Decision $default): bool
    {
        foreach (array_keys($this->levels + $this->overrides) as $name) {
            $selected = $this->select((string) $name);
            if ($selected && $service->decide($caller, $default, $selected)->visible()) {
                return true;
            }
        }
        foreach ($this->selectors ?: [new Policy()] as $name => $rule) {
            if ($this->selectors && !isset($this->patterns[$name]) && isset($this->levels[$name])) {
                continue;
            }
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
     * Validate bindings and overlaps before publication.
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
            $names[$name] = $this->apply((string) $name, $this->selectors[$name]);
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
            return $this->apply($name, new Policy());
        }

        $exact = isset($this->patterns[$name]) ? null : ($this->selectors[$name] ?? null);

        $rule = isset($this->aliases[$name]) ? $exact : $this->match($name, $exact);

        return $rule ? $this->apply($name, $rule, null === $exact) : null;
    }

    /** Exact overrides can refine a selection but can never publish an unselected operation. */
    private function apply(string $name, Policy $rule, bool $wildcard = false): Policy
    {
        if (isset($this->levels[$name])) {
            $rule = $rule->withAccess(Decision::from($this->levels[$name]), $wildcard);
        }
        $groups = $this->overrides[$name] ?? null;

        return $groups ? $rule->withGroups($groups->permit ?? [], $groups->deny ?? []) : $rule;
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
