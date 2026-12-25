<?php

declare(strict_types=1);

namespace App\Admin;

use App\Access\Principal;
use App\Account\Accounts;
use App\Account\ConfirmationMail;
use App\Account\Passwords;
use App\Account\Verification;
use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\Settings;
use App\Gateway\ToolFailure;
use App\Logging\EventLog;
use App\Storage\Database;

/** The shared command surface. HTTP adapters must first establish explicit administrator authority. */
final readonly class Administration
{
    public const ACTIONS = [
        'users.list' => [],
        'users.create' => ['email', 'password'],
        'users.assign' => ['id', 'role', 'groups'],
        'users.revoke' => ['id'],
        'users.resend' => ['id'],
        'settings.show' => [],
        'settings.update' => [],
        'tools.list' => ['connection', 'search', 'user'],
        'discover' => ['connection', 'user'],
        'definitions.show' => [],
        'sync.import' => ['revision'],
        'sync.export' => ['revision'],
        'sync.check' => [],
        'logs.list' => ['category'],
        ...DefinitionEditor::ACTIONS,
    ];

    public function __construct(
        private Accounts $accounts,
        private Passwords $passwords,
        private Verification $verification,
        private ConfirmationMail $mail,
        private Database $db,
        private Settings $settings,
        private ConfigLoader $config,
        private DefinitionEditor $editor,
        private DefinitionSync $sync,
        private Inventory $inventory,
        private EventLog $events,
    ) {
    }

    /** @return array<string,mixed> Never include credentials in a result or diagnostic. */
    public function run(string $action, #[\SensitiveParameter] \stdClass $input, ?Principal $actor = null): array
    {
        self::validate($action, $input);
        try {
            $result = $this->dispatch($action, $input, $actor ?? new Principal('console', 'console', [], 'system'));
        } catch (ToolFailure) {
            throw new \DomainException('discover' === $action ? 'discovery_failed' : 'invalid_definition');
        } catch (InvalidConfiguration | \JsonException | \TypeError | \ValueError) {
            throw new \DomainException('settings.update' === $action ? 'invalid_setting' : 'invalid_definition');
        }
        if (!str_ends_with($action, '.list') && !str_ends_with($action, '.show') && 'sync.check' !== $action) {
            $this->events->record('admin', $action, ['principal' => $actor?->key() ?? 'console']);
        }

        return $result;
    }

    /** Reject misspelled or ambiguous targets before interpreting a tool edit as a connection-wide change. */
    private static function validate(string $action, #[\SensitiveParameter] \stdClass $input): void
    {
        if ('settings.update' === $action) {
            return; // Settings validates field names, locks, types and explicit null resets together.
        }
        $keys = self::ACTIONS[$action] ?? throw new \DomainException('invalid_definition');
        if (array_diff(array_keys((array) $input), $keys) || isset($input->connection, $input->prefix)) {
            throw new \DomainException('invalid_definition');
        }
        foreach ((array) $input as $key => $value) {
            $valid = match ($key) {
                'definition' => $value instanceof \stdClass,
                'groups' => is_array($value),
                'select' => is_bool($value),
                'specification' => null === $value || is_string($value),
                default => is_string($value),
            };
            if (!$valid) {
                throw new \DomainException('invalid_definition');
            }
        }
    }

    /** @return array<string,mixed> */
    private function dispatch(string $action, #[\SensitiveParameter] \stdClass $data, Principal $actor): array
    {
        if (isset(DefinitionEditor::ACTIONS[$action])) {
            return ['revision' => $this->editor->edit($action, $data)];
        }
        if ('definitions.show' === $action) {
            $doc = $this->config->definitions();

            return ['definition' => $doc, 'revision' => DefinitionSync::revision($doc)];
        }
        if ('users.resend' === $action) {
            $user = $this->accounts->require($data->id ?? '');
            if (!$user->mustVerify || $user->verified) {
                throw new \DomainException('account_changed');
            }
            $this->verification->request('register', $user->email, $user);

            return ['user' => $user->summary()];
        }
        if ('users.assign' === $action || 'users.revoke' === $action) {
            return $this->db->transaction(function () use ($data, $action) {
                $user = $this->accounts->require($data->id ?? '');
                if ('users.assign' === $action) {
                    $this->accounts->assign($user->id, $data->role ?? '', $data->groups ?? $user->groups);
                } else {
                    $this->accounts->key($user, revoke: true);
                }

                return ['user' => $this->accounts->require($user->id)->summary()];
            });
        }
        if ('discover' === $action || 'tools.list' === $action) {
            $caller = isset($data->user) ? $this->config->load()->principal($data->user) : $actor;

            return 'discover' === $action
                ? $this->inventory->discover($data->connection ?? '', $caller)
                : ['tools' => $this->inventory->tools($caller, $data->connection ?? '', $data->search ?? '')];
        }

        return match ($action) {
            'users.create' => $this->create($data),
            'users.list' => ['users' => $this->accounts->users()],
            'settings.show' => ['fields' => $this->settings->fields()],
            'settings.update' => $this->update($data),
            'sync.import' => ['revision' => $this->sync->import(expected: $data->revision ?? null)],
            'sync.export' => ['revision' => $this->sync->export(expected: $data->revision ?? null)],
            'sync.check' => ['revision' => $this->sync->import(true)],
            'logs.list' => ['events' => $this->events->recent($data->category ?? '')],
            default => throw new \DomainException('invalid_definition'),
        };
    }

    /** @return array<string,mixed> New accounts require a separate administrator decision. */
    private function create(#[\SensitiveParameter] \stdClass $data): array
    {
        if (!$this->db->get('founder')) {
            throw new \DomainException('access_denied');
        }
        $hash = isset($data->password) ? $this->passwords->hash($data->password, $data->password) : null;
        $account = $this->db->transaction(
            fn () => $this->accounts->create($data->email ?? '', $hash, $this->mail->enabled()),
        );
        if ($account->mustVerify) {
            $this->verification->request('register', $account->email, $account);
        }

        return ['user' => $account->summary()];
    }

    /** @return array<string,mixed> Roll back conflicting environment, policy, URL or sync changes as one unit. */
    private function update(#[\SensitiveParameter] \stdClass $data): array
    {
        return $this->db->transaction(function () use ($data) {
            $this->settings->save((array) $data);
            $config = $this->config->load();
            if ($this->mail->enabled() && !$config->security->origin) {
                throw new \DomainException('missing_origin');
            }
            if (array_intersect_key((array) $data, Settings::GROUPS['sync'])) {
                $this->db->put('watch.next', null);
            }
            $this->sync->validatePath();

            return ['fields' => $this->settings->fields()];
        });
    }
}
