<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Access\Decision;
use App\Assistant\Assistant;
use App\Catalog\Catalog;
use App\Catalog\Entry;
use App\Confirmation\Approvals;
use App\Credentials\PersonalTokens;
use App\Discovery\McpUpstream;
use App\Workflow\Runner;
use Opis\JsonSchema\CompliantValidator;

/**
 * The shared execution boundary for gateway operations and qualified calls.
 *
 * @phpstan-import-type Event from Activity
 * @phpstan-import-type Document from OpenApi
 * @phpstan-import-type ToolDescription from Entry
 * @phpstan-type Profile array{
 *     id: string, username: string, groups: list<string>, last_seen: string|null, activity?: list<Event>,
 *     status?: 'ok', services?: list<array{
 *         id: string, name: string, prefix: string, credentials_configured: bool,
 *         last_call: array{time: string, outcome: string}|null
 *     }>
 * }
 */
final readonly class Gateway
{
    public function __construct(
        private HttpExecutor $http,
        private Activity $activity,
        private McpUpstream $mcp,
        private Assistant $assistant,
        private ?PersonalTokens $personal = null,
        private ?Approvals $approvals = null,
    ) {
    }

    /**
     * @param array<string, mixed> $args Unvalidated input from either transport.
     * @return array<string, mixed> The selected operation's response.
     * @throws ToolFailure for unavailable operations or invalid arguments
     */
    public function run(Catalog $catalog, string $name, array $args): array
    {
        return $this->dispatch($catalog, $name, $args, null);
    }

    /**
     * Route nested calls through the same authorization, validation and audit boundaries.
     *
     * @param array<string, mixed> $args
     * @return ($name is 'call' ? array{result: mixed, ...} : array<string, mixed>)
     */
    private function dispatch(Catalog $catalog, string $name, array $args, ?Runner $runner): array
    {
        $definition = Definitions::all($catalog)[$name] ?? throw new ToolFailure('unknown_tool', 404);
        $start = hrtime(true);
        $attempt = null;
        $outcome = 'failure';
        try {
            $this->validate((object) $args, $definition->inputSchema);
            if ('call' === $name) {
                [$attempt, $args['arguments']] = $this->authorize(
                    $catalog,
                    $args['tool'],
                    $args['arguments'],
                    $runner?->deadline
                );
            }
            $result = match ($name) {
                'list' => $catalog->page($args),
                'config' => $catalog->configure($args),
                'help' => $this->help($catalog, $args),
                'call' => $this->execute($catalog, $attempt, $args['arguments'], $runner),
                'status' => $this->profile($catalog, false),
                'user' => $this->user($catalog, $args),
                'ask' => $this->assistant->ask($catalog, $args['question']),
                default => throw new ToolFailure('unknown_tool', 404),
            };
            $outcome = 'success';

            return $result;
        } catch (ToolFailure $error) {
            $outcome = $error->getMessage();
            throw $error;
        } finally {
            $this->activity->record($catalog->caller, $name, $outcome, $start, $attempt);
        }
    }

    /**
     * Allocate workflow state only for a composed call, shared by its descendants.
     *
     * @return array{result: mixed, completed?: list<string>, skipped?: list<string>}
     */
    private function execute(Catalog $catalog, Entry $entry, \stdClass $input, ?Runner $runner): array
    {
        if ($workflow = $entry->operation->workflow) {
            $runner ??= new Runner();

            return $runner->run($workflow, $input, fn (string $target, \stdClass $arguments) =>
                $this->dispatch($catalog, 'call', ['tool' => $target, 'arguments' => $arguments], $runner));
        }

        return null === $entry->operation->method
            ? $this->mcp->execute($entry, $input, $runner?->deadline)
            : $this->http->execute($entry, $input, $runner?->deadline);
    }

    /** @return array{Entry, \stdClass} Authorized target and complete upstream arguments for this invocation. */
    private function authorize(Catalog $catalog, string $name, \stdClass $arguments, ?Deadline $deadline): array
    {
        $entry = $catalog->lookup($name, $deadline);
        if (!$entry->access->callable()) {
            throw new ToolFailure('tool_on_hold', 403);
        }
        $this->validate($arguments, $entry->operation->schema);

        $input = $entry->operation->binding?->apply($arguments) ?? $arguments;
        if (Decision::Confirm === $entry->access) {
            if (!$catalog->canConfirm()) {
                throw new ToolFailure('managed_account_required', 403);
            }
            if (!$this->approvals || !$catalog->publicOrigin()) {
                throw new ToolFailure('confirmation_unavailable', 503);
            }
            $this->approvals->authorize(
                $catalog->caller,
                $entry,
                $input,
                $catalog->publicOrigin(),
                $catalog->confirmation->requestTtl,
            );
        }
        $target = $catalog->target($entry->service, $deadline);

        return [new Entry($target, $entry->operation, $entry->access), $input];
    }

    /**
     * Preserve object and array distinctions in dynamically selected JSON schemas.
     *
     * @param array<string, mixed> $schema
     */
    private function validate(\stdClass $input, array $schema): void
    {
        $contract = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        if (!(new CompliantValidator())->validate($input, $contract)->isValid()) {
            throw new ToolFailure('invalid_arguments');
        }
    }

    /**
     * Resolve explicit selectors without guessing between tool and service names.
     *
     * @param array{service?: string, tool?: string} $args
     * @return Document|ToolDescription|array{tools: list<\Mcp\Schema\Tool>, instructions: list<string>}
     */
    private function help(Catalog $catalog, array $args): array
    {
        if (isset($args['service'], $args['tool'])) {
            throw new ToolFailure('ambiguous_help_target');
        }
        if (isset($args['service'])) {
            return OpenApi::document($catalog, $args['service']);
        }
        if (isset($args['tool'])) {
            return $catalog->lookup($args['tool'])->describe();
        }

        return [
            'tools' => [...array_values(Definitions::all($catalog)), ...Definitions::published($catalog)],
            'instructions' => $catalog->instructions,
        ];
    }

    /**
     * Only a short-lived setup code can travel through a model. Secret entry happens in the browser.
     *
     * @param array{action?: string, service?: string} $args
     * @return (Profile|array{service: string, deleted: true}
     *     |array{services: list<array{id: string, name: string, prefix: string, stored: bool}>}
     *     |array{service: string, url: string, expires_in: int, credential_format: string, code: string})
     */
    private function user(Catalog $catalog, array $args): array
    {
        $action = $args['action'] ?? 'profile';
        if ('profile' === $action && !isset($args['service'])) {
            return $this->profile($catalog, true);
        }
        if ('credentials' === $action && !isset($args['service'])) {
            $services = [];
            foreach ($catalog->services as $item) {
                $service = $catalog->service($item['id']);
                if ($service->auth?->personal()) {
                    $services[] = $item + ['stored' => null !== $this->personal->get($catalog->caller, $service)];
                }
            }

            return ['services' => $services];
        }
        if (!isset($args['service']) || !in_array($action, ['credential_start', 'credential_delete'], true)) {
            throw new ToolFailure('invalid_arguments');
        }
        $target = $catalog->personal($args['service']);
        if ('credential_delete' === $action) {
            $this->personal->delete($catalog->caller, $target);

            return ['service' => $target->id, 'deleted' => true];
        }

        return [
            'service' => $target->id,
            'url' => $catalog->publicOrigin() . '/credentials',
            'expires_in' => PersonalTokens::LIFETIME,
            'credential_format' => 'basic' === $target->auth->type ? 'user:pass' : 'value',
            'code' => $this->personal->start($catalog->caller, $target),
        ];
    }

    /**
     * Read only the current identity and local activity, without probing upstream targets.
     *
     * @return Profile
     */
    private function profile(Catalog $catalog, bool $includeActivity): array
    {
        $caller = $catalog->caller;
        $activity = $this->activity->recent($caller);
        $profile = [
            'id' => $caller->id,
            'username' => $caller->username,
            'groups' => $caller->groups,
            'last_seen' => $activity[0]['time'] ?? null,
        ];

        if ($includeActivity) {
            return $profile + ['activity' => $activity];
        }
        $services = [];
        foreach ($catalog->services as $item) {
            $connection = $catalog->service($item['id']);
            $services[] = $item + [
                'credentials_configured' => null !== $connection->auth || null !== $connection->credential,
                'last_call' => $this->activity->lastCall($caller, $connection->targetKey()),
            ];
        }

        return $profile + ['status' => 'ok', 'services' => $services];
    }
}
