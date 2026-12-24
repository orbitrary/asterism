<?php

declare(strict_types=1);

namespace App\Credentials;

use App\Access\Principal;
use App\Catalog\Connection;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
use App\Storage\Vault;
use Psr\Clock\ClockInterface;

/** Bind personal credentials and one-use entry codes to the same immutable owner and destination. */
final readonly class PersonalTokens
{
    public const LIFETIME = 300;

    public function __construct(private Vault $vault, private ClockInterface $clock)
    {
    }

    /** A disabled personal provider never reads an old secret. */
    public function get(Principal $caller, Connection $service): ?string
    {
        if (!$service->auth?->personal()) {
            return null;
        }

        $scope = self::scope($caller, $service);

        return $this->forTool(fn () => $this->vault->get('credential', $scope)['value'] ?? null);
    }

    /** Replace the previous pending code. Keep only a verifier, even inside the encrypted record. */
    public function start(Principal $caller, Connection $service): string
    {
        $scope = self::scope($caller, $service);
        $code = bin2hex(random_bytes(16));
        $this->forTool(fn () => $this->vault->put(
            'credential-code',
            $scope,
            ['digest' => hash('sha256', $code)],
            $this->clock->now()->getTimestamp() + self::LIFETIME
        ));

        return $code;
    }

    /** Validate before consuming. A wrong code must not cancel the owner's current request. */
    public function save(
        Principal $caller,
        Connection $service,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] string $value,
    ): void {
        $scope = self::scope($caller, $service);
        // Stored Basic credentials use URI escapes. A percent sign typed in the form is always literal.
        if ('basic' === $service->auth->type) {
            $value = str_replace('%', '%25', $value);
        }
        $service->auth->headers($value);
        $this->vault->locked($scope, function () use ($scope, $code, $value) {
            $pending = $this->vault->get('credential-code', $scope);
            if (
                !$pending || !hash_equals($pending['digest'], hash('sha256', $code))
                || null === $this->vault->pull('credential-code', $scope)
            ) {
                throw new ToolFailure('invalid_credential_code');
            }
            $this->vault->put('credential', $scope, ['value' => $value]);
        });
    }

    /** Invalidate pending entry before deleting the secret so an old form cannot restore it. */
    public function delete(Principal $caller, Connection $service): void
    {
        $scope = self::scope($caller, $service);
        $this->forTool(fn () => $this->vault->locked($scope, function () use ($scope) {
            $this->vault->delete('credential-code', $scope);
            $this->vault->delete('credential', $scope);
        }));
    }

    /**
     * Return a consistent tool failure on both transports. Browser submissions handle storage errors separately.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    private function forTool(callable $action): mixed
    {
        try {
            return $action();
        } catch (StorageFailure) {
            throw new ToolFailure('credentials_unavailable', 503);
        }
    }

    /** Caller policy is checked in Catalog. Bind storage to services explicitly configured for personal use. */
    private static function scope(Principal $caller, Connection $service): string
    {
        if (!$service->auth?->personal()) {
            throw new ToolFailure('personal_credentials_disabled', 403);
        }

        return $caller->key() . '.' . $service->targetKey();
    }
}
