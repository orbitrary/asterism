<?php

declare(strict_types=1);

namespace App\Command;

use App\Access\Decision;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\Entry;
use App\Catalog\Operation;
use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Credentials\Resolver;
use App\Discovery\Discovery;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Export a local principal's visible MCP and OpenAPI selectors for review in Semaphore.
 *
 * @phpstan-import-type ToolDescription from Entry
 * @phpstan-type Selector array{
 *     name: string, permit?: list<string>, deny?: list<string>, policy?: string, access?: string,
 *     state?: 'hold'|'confirm', alias_of?: string, description?: string, fixed?: \stdClass, expose?: list<string>
 * }
 * @phpstan-type Changes array{added: list<string>, removed: list<string>, changed: list<string>}
 * @phpstan-type Unsupported list<array{name: string, reason: string}>
 * @phpstan-type Listing Changes|array{tools: list<Selector>}|array{
 *     tools: list<ToolDescription>, unsupported: Unsupported
 * }|array{candidates: list<array{name: string}>, unsupported: Unsupported}
 */
#[AsCommand(
    name: 'asterism:discover',
    description: 'Refresh and export visible MCP and OpenAPI tools for a local user.',
)]
final readonly class DiscoverCommand
{
    public function __construct(
        private ConfigLoader $config,
        private Discovery $discovery,
        private ?Resolver $resolver = null,
    ) {
    }

    /** Only the default single-service export is a tool file. Reports are for operator review. */
    public function __invoke(
        OutputInterface $output,
        #[Argument('MCP or OpenAPI service ID')] ?string $service = null,
        #[Option('Local user ID whose access rules apply')] ?string $user = null,
        #[Option('yaml or json')] string $format = 'yaml',
        #[Option('Show changes since the cached listing')] bool $diff = false,
        #[Option('Show visible contracts and reasons for skipped operations')] bool $report = false,
        #[Option('List unselected upstream names without updating the catalog')] bool $candidates = false,
        #[Option('Do not replace cached listings')] bool $dryRun = false,
    ): int {
        if (null === $user || !in_array($format, ['yaml', 'json'], true)) {
            $output->writeln('Specify --user and a supported format (yaml or json).');

            return Command::INVALID;
        }

        $modes = array_keys(array_filter(['diff' => $diff, 'report' => $report, 'candidates' => $candidates]));
        if (count($modes) > 1) {
            $output->writeln('Choose only one of --diff, --report or --candidates.');

            return Command::INVALID;
        }

        try {
            $data = $this->export($service, $user, $modes[0] ?? 'selectors', $dryRun);
        } catch (InvalidConfiguration | ToolFailure | StorageFailure | \DomainException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }
        $output->writeln(
            'json' === $format
                ? json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
                : rtrim(Yaml::dump($data, 6, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP)),
            OutputInterface::OUTPUT_RAW
        );

        return Command::SUCCESS;
    }

    /**
     * A deployment must not silently interpret an unavailable service as an empty catalog.
     *
     * @return Listing|\stdClass Unscoped reports are maps even for empty or numeric service IDs.
     */
    private function export(?string $service, string $user, string $mode, bool $dryRun): array|\stdClass
    {
        $config = $this->config->load();
        $caller = $config->principal($user);
        $data = [];
        foreach ($config->connections as $target) {
            if (
                (null !== $service && $service !== $target->id)
                || !$target->discovery?->visible($caller, $target->policy, $config->default)
            ) {
                continue;
            }

            // A grant for one selected tool cannot authorize inspection of other upstream names.
            if ('candidates' === $mode && !$target->policy->decide($caller, $config->default)->visible()) {
                continue;
            }

            if ($target->auth && null === $target->openApi?->contents) {
                $target = $this->resolver?->resolve($target, $caller, $config->security)
                    ?? throw new InvalidConfiguration('No credential resolver.');
            }
            $data[$target->id] = $this->listing($target, $caller, $config->default, $mode, $dryRun);
        }

        return null === $service
            ? (object) $data
            : ($data[$service] ?? throw new InvalidConfiguration('Unknown or unavailable discovery service.'));
    }

    /**
     * Compare selected tools with the existing snapshot or review unselected names independently.
     *
     * @return Listing
     */
    private function listing(
        Connection $target,
        Principal $caller,
        Decision $default,
        string $mode,
        bool $dryRun,
    ): array {
        if ('candidates' === $mode) {
            return $this->discovery->candidates($target, $caller);
        }

        $previous = 'diff' === $mode ? $this->discovery->previous($target, $caller) : [];
        $snapshot = $this->discovery->inspect($target, $caller, $default, $dryRun);
        $entries = $this->visible($target, $caller, $default, $snapshot['tools']);

        return match ($mode) {
            'report' => [
                'tools' => array_values(array_map(static fn (Entry $entry) => $entry->describe(), $entries)),
                'unsupported' => $snapshot['unsupported'],
            ],
            'diff' => $this->changes($this->visible($target, $caller, $default, $previous), $entries),
            default => $this->selectors($entries),
        };
    }

    /**
     * @param array<string, Operation> $tools
     * @return array<array-key, Entry> Entries indexed by unqualified local name.
     */
    private function visible(Connection $service, Principal $caller, Decision $default, array $tools): array
    {
        $entries = [];
        foreach ($tools as $tool) {
            $decision = $service->policy->decide($caller, $default, $tool->policy);
            if ($decision->visible()) {
                $local = substr($tool->name, strlen($service->prefix) + 1);
                $entries[$local] = new Entry($service, $tool, $decision);
            }
        }

        return $entries;
    }

    /**
     * Compare mappings as well as names, without printing private paths or credentials.
     *
     * @param array<array-key, Entry> $before
     * @param array<array-key, Entry> $after
     * @return Changes
     */
    private function changes(array $before, array $after): array
    {
        $changed = [];
        foreach (array_intersect_key($after, $before) as $name => $entry) {
            if ($this->canonical($entry->operation) !== $this->canonical($before[$name]->operation)) {
                $changed[] = (string) $name;
            }
        }

        return [
            'added' => array_map('strval', array_keys(array_diff_key($after, $before))),
            'removed' => array_map('strval', array_keys(array_diff_key($before, $after))),
            'changed' => $changed,
        ];
    }

    /** Ignore map key order across cache encodings while preserving lists and scalar types. */
    private function canonical(mixed $value): mixed
    {
        if (is_object($value) || (is_array($value) && !array_is_list($value))) {
            $fields = (array) $value;
            ksort($fields, SORT_STRING);

            return ['map' => array_map($this->canonical(...), $fields)];
        }

        return is_array($value) ? array_map($this->canonical(...), $value) : $value;
    }

    /**
     * Preserve each matching tool rule so a reviewed export cannot widen its scope.
     *
     * @param array<array-key, Entry> $entries
     * @return array{tools: list<Selector>}
     */
    private function selectors(array $entries): array
    {
        if (!$entries) {
            throw new InvalidConfiguration('No visible tools. Refusing to export an empty allowlist. Check --report.');
        }
        $rows = [];
        foreach ($entries as $name => $entry) {
            $rule = $entry->operation->policy;
            $alias = (string) $name !== $entry->operation->upstreamName;
            $rows[] = array_filter([
                'name' => (string) $name,
                'alias_of' => $alias ? $entry->operation->upstreamName : null,
                'description' => $alias ? $entry->operation->description : null,
                'fixed' => $entry->operation->binding?->fixed,
                'expose' => $entry->operation->binding?->expose,
                'permit' => $rule->permit,
                'deny' => $rule->deny,
                'policy' => $rule->fallback?->value,
                'state' => $rule->state(),
                'access' => $rule->access?->value,
            ], static fn ($value) => null !== $value && [] !== $value);
        }

        return ['tools' => $rows];
    }
}
