<?php

declare(strict_types=1);

namespace App\Storage;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Encrypted database records with a file adapter for legacy imports and standalone callers. */
final readonly class Vault
{
    private VaultFiles|DatabaseVault $files;
    private VaultCipher $cipher;

    /** Always keep key material outside the database and any portable configuration documents. */
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/data')] string $directory,
        #[Autowire('%env(default::ASTERISM_VAULT_KEYS)%')] #[\SensitiveParameter] ?string $keys,
        private ClockInterface $clock = new NativeClock(),
        ?Database $database = null,
    ) {
        $this->cipher = new VaultCipher($keys);
        $this->files = $database
            ? new DatabaseVault($database, $this->cipher, $directory, $clock)
            : new VaultFiles($directory);
    }

    /** Test key configuration without accessing the filesystem. */
    public function configured(): bool
    {
        return $this->cipher->configured();
    }

    /** Return 32 raw bytes scoped to the current primary key and this purpose. */
    public function derive(string $purpose): string
    {
        return $this->cipher->derive($purpose);
    }

    /** A single lock covers all keys. Keep callbacks local and short. */
    public function locked(#[\SensitiveParameter] string $key, callable $action): mixed
    {
        if (!$this->configured()) {
            throw new StorageFailure('storage_not_configured');
        }

        return $this->files->locked($action);
    }

    /**
     * Return a live record, or null for a missing or expired entry.
     *
     * @return array<array-key, mixed>|null
     */
    public function get(string $namespace, #[\SensitiveParameter] string $id): ?array
    {
        return $this->read(self::name($namespace, $id), false);
    }

    /**
     * Consume a live record exactly once across cooperating processes.
     *
     * @return array<array-key, mixed>|null
     */
    public function pull(string $namespace, #[\SensitiveParameter] string $id): ?array
    {
        return $this->read(self::name($namespace, $id), true);
    }

    /**
     * Authenticate before using any data, including expiry.
     *
     * @return array<array-key, mixed>|null
     */
    private function read(string $name, bool $consume): ?array
    {
        return $this->locked($name, function () use ($name, $consume) {
            $record = $this->files->read($name);
            if (null === $record) {
                return null;
            }
            [$value, $expiresAt] = $this->cipher->open($name, $record);
            $expired = null !== $expiresAt && $expiresAt <= $this->clock->now()->getTimestamp();
            if ($expired || $consume) {
                $this->files->remove($name);
            }

            return $expired ? null : $value;
        });
    }

    /**
     * Replace a JSON-compatible array. Expiry is an absolute Unix timestamp.
     *
     * @param array<array-key, mixed> $value
     */
    public function put(
        string $namespace,
        #[\SensitiveParameter] string $id,
        #[\SensitiveParameter] array $value,
        ?int $expiresAt = null,
    ): void {
        $name = self::name($namespace, $id);
        $record = $this->cipher->seal($name, $value, $expiresAt);
        $this->locked($name, fn () => $this->files->write($name, $record, null !== $expiresAt));
    }

    /** Revoke an entry even when its key has been retired. Missing entries need no action. */
    public function delete(string $namespace, #[\SensitiveParameter] string $id): void
    {
        $name = self::name($namespace, $id);
        $this->locked($name, fn () => $this->files->remove($name));
    }

    /** Process one bounded batch without waiting for a busy writer. Reads always enforce expiry. */
    public function cleanup(int $limit = 16): void
    {
        if (!$this->configured() || $limit < 1) {
            return;
        }
        $this->files->locked(function () use ($limit) {
            foreach ($this->files->batch($limit) as $name) {
                if (null !== $this->read($name, false)) {
                    $this->files->defer($name);
                }
            }
        }, true);
    }

    /** Re-encrypt previous-key records under the active key. A restart can safely repeat the pass. */
    public function rotate(): int
    {
        return $this->locked('rotate', function () {
            $changed = 0;
            foreach ($this->files->all() as $name) {
                $record = $this->files->read($name) ?? throw new StorageFailure('storage_invalid_record');
                [$value, $expiresAt, $active] = $this->cipher->open($name, $record);
                if (!$active) {
                    $this->files->write($name, $this->cipher->seal($name, $value, $expiresAt), null !== $expiresAt);
                    ++$changed;
                }
            }

            return $changed;
        });
    }

    /** The filename also authenticates the namespace and ID. Neither is used directly as a path. */
    private static function name(string $namespace, #[\SensitiveParameter] string $id): string
    {
        if (!preg_match('/\A[a-z0-9_-]{1,64}\z/', $namespace) || '' === $id || strlen($id) > 4096) {
            throw new StorageFailure('storage_invalid_scope');
        }

        return hash('sha256', $namespace . "\0" . $id) . '.vault';
    }
}
