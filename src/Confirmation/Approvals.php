<?php

declare(strict_types=1);

namespace App\Confirmation;

use App\Access\Principal;
use App\Catalog\Entry;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
use App\Storage\Vault;
use Psr\Clock\ClockInterface;

/**
 * Serialize decisions and consumption in the same vault lock. No browser operation runs a tool.
 *
 * @phpstan-import-type Keys from RequestedCall
 * @phpstan-import-type Details from RequestedCall
 * @phpstan-type Pending array{revision: ?string, keys: Keys, details: Details}
 */
final readonly class Approvals
{
    public function __construct(private Vault $vault, private Passwords $passwords, private ClockInterface $clock)
    {
    }

    /** Only confirmed operations reach this gate, after normal policy checks and argument binding. */
    public function authorize(
        Principal $caller,
        Entry $entry,
        #[\SensitiveParameter] \stdClass $input,
        string $origin,
        int $requestTtl = 300,
    ): void {
        $call = new RequestedCall($caller, $entry, $input, $origin);
        try {
            $this->vault->locked($call->id, function () use ($call, $requestTtl) {
                $revision = $this->passwords->current($call->id);
                $answer = $revision ? $this->answer($call->keys, $revision) : null;
                if (null === $answer) {
                    throw $this->request($call, $revision, $requestTtl);
                }
                if (!$answer) {
                    throw new ToolFailure('confirmation_denied', 403);
                }
            });
        } catch (StorageFailure $error) {
            if ('storage_invalid_data' === $error->getMessage()) {
                throw new ToolFailure('confirmation_too_large', 413);
            }
            throw new ToolFailure('confirmation_unavailable', 503);
        }
    }

    /** @return Details The password proof must match the stable account ID and current verifier. */
    public function details(string $id, string $code, string $revision): array
    {
        return $this->vault->locked($id, fn () => $this->pending($id, $code, $revision)['details']);
    }

    /** A single-use receipt expires five minutes after the answer. Remembered choices have a fixed duration. */
    public function decide(
        string $id,
        string $code,
        string $revision,
        bool $approve,
        ?string $scope = null,
        int $minutes = 60,
    ): void {
        $now = $this->clock->now()->getTimestamp();
        if (null !== $scope && !in_array($scope, ['tool', 'connection'], true)) {
            throw new ToolFailure('invalid_confirmation_scope');
        }
        if (null !== $scope && ($minutes < 1 || $minutes > intdiv(PHP_INT_MAX - $now, 60))) {
            throw new ToolFailure('invalid_duration');
        }
        $expires = $now + (null === $scope ? 300 : $minutes * 60);
        $this->vault->locked($id, function () use ($id, $code, $revision, $approve, $scope, $expires) {
            $pending = $this->pending($id, $code, $revision);
            $keys = $pending['keys'];
            $this->vault->delete('confirmation-request', $id . $code);
            $this->vault->delete('confirmation-index', $keys['once']);
            $this->vault->put('confirmation-answer', $keys[$scope ?? 'once'], [
                'revision' => $revision, 'approve' => $approve,
            ], $expires);
            if (null !== $scope) {
                $saved = $this->remembered($id, $revision);
                $saved[$keys[$scope]] = [
                    'service' => $pending['details']['service'],
                    'tool' => 'tool' === $scope ? $pending['details']['tool'] : null,
                    'approve' => $approve, 'expires' => $expires,
                ];
                $this->vault->put('confirmation-list', $id, $saved, max(array_column($saved, 'expires')));
            }
        });
    }

    /** @return array<string,array{service:string,tool:?string,approve:bool,expires:int}> */
    public function remembered(string $id, string $revision): array
    {
        $saved = $this->vault->get('confirmation-list', $id) ?? [];
        foreach ($saved as $key => $answer) {
            $record = $this->vault->get('confirmation-answer', $key);
            if (($record['revision'] ?? null) !== $revision) {
                unset($saved[$key]);
            }
        }

        return $saved;
    }

    /** Withdraw only a remembered grant belonging to the signed-in owner. */
    public function withdraw(string $id, string $revision, string $key): void
    {
        $this->vault->locked($id, function () use ($id, $revision, $key) {
            if (isset($this->remembered($id, $revision)[$key])) {
                $this->vault->delete('confirmation-answer', $key);
            }
        });
    }

    /** @param Keys $keys A connection decision covers all its confirmation-gated tools. */
    private function answer(array $keys, string $revision, bool $consume = true): ?bool
    {
        foreach ($keys as $scope => $key) {
            $answer = $consume && 'once' === $scope
                ? $this->vault->pull('confirmation-answer', $key)
                : $this->vault->get('confirmation-answer', $key);
            if (($answer['revision'] ?? null) === $revision) {
                return $answer['approve'];
            }
        }

        return null;
    }

    /** Reuse one live request for identical calls. Repeated polls never extend its expiry. */
    private function request(RequestedCall $call, ?string $revision, int $ttl): ToolFailure
    {
        $key = $call->keys['once'];
        $now = $this->clock->now()->getTimestamp();
        $code = $this->vault->get('confirmation-index', $key)['code'] ?? null;
        if ($code) {
            $pending = $this->vault->get('confirmation-request', $call->id . $code);
            if ($pending && (!isset($pending['revision']) || $pending['revision'] === $revision)) {
                return $call->challenge($code, $pending['details']['expires'] - $now, !$revision);
            }
        }
        $code = bin2hex(random_bytes(16));
        $end = $now + $ttl;
        $this->vault->put('confirmation-request', $call->id . $code, [
            'revision' => $revision, 'keys' => $call->keys, 'details' => $call->details($end),
        ], $end);
        $this->vault->put('confirmation-index', $key, ['code' => $code], $end);

        return $call->challenge($code, $ttl, !$revision);
    }

    /** @return Pending A code alone never authenticates the user or supplies decision data. */
    private function pending(string $id, string $code, string $revision): array
    {
        if (
            !preg_match('/\A[a-f0-9]{32}\z/', $code)
            || $revision !== $this->passwords->current($id)
        ) {
            throw new ToolFailure('invalid_confirmation', 403);
        }
        $pending = $this->vault->get('confirmation-request', $id . $code);
        if (
            !$pending || ($pending['revision'] ?? $revision) !== $revision
            || null !== $this->answer($pending['keys'], $revision, consume: false)
            || ($this->vault->get('confirmation-index', $pending['keys']['once'])['code'] ?? null) !== $code
        ) {
            throw new ToolFailure('invalid_confirmation', 410);
        }

        return $pending;
    }
}
