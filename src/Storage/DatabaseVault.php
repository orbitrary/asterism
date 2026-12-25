<?php

declare(strict_types=1);

namespace App\Storage;

use App\Gateway\ToolFailure;
use App\OAuth\OAuthFailure;
use Psr\Clock\ClockInterface;

/** Store only ciphertext. Import the original vault once without altering the rollback copy. */
final class DatabaseVault
{
    private bool $initialized = false;

    public function __construct(
        private readonly Database $db,
        private readonly VaultCipher $cipher,
        private readonly string $directory,
        private readonly ClockInterface $clock,
    ) {
    }

    /** Commit challenges and replay revocations even when the protocol reports a refusal. */
    public function locked(callable $action, bool $maintenance = false): mixed
    {
        try {
            if (!$this->initialized) {
                $this->migrate();
                // An outer transaction may still roll back the first import and its completion marker.
                $this->initialized = !$this->db->connection()->inTransaction();
            }
            if ($maintenance && !$this->batch(1)) {
                return null;
            }
            $result = $this->db->transaction(static function () use ($action) {
                try {
                    return $action();
                } catch (ToolFailure | OAuthFailure $error) {
                    return $error;
                }
            });
            if ($result instanceof \Throwable) {
                throw $result;
            }

            return $result;
        } catch (\PDOException) {
            throw new StorageFailure('storage_unavailable');
        }
    }

    /** Verify every existing record with the installed key ring before switching storage. */
    private function migrate(): void
    {
        if (null !== $this->db->get('vault-imported')) {
            return;
        }
        $this->db->transaction(function () {
            if (null !== $this->db->get('vault-imported')) {
                return;
            }
            if (is_dir($this->directory) || is_link($this->directory)) {
                $legacy = new VaultFiles($this->directory);
                $legacy->locked(function () use ($legacy) {
                    foreach ($legacy->all() as $name) {
                        $record = $legacy->read($name) ?? throw new StorageFailure('storage_invalid_record');
                        $this->write($name, $record, true);
                    }
                });
            }
            $this->db->put('vault-imported', '1');
        });
    }

    /** Decode only the storage envelope. The caller authenticates the ciphertext. */
    public function read(string $name): ?string
    {
        $raw = $this->db->run('SELECT payload FROM asterism_vault WHERE slot = ?', [$name])->fetchColumn();

        if (false === $raw) {
            return null;
        }

        return base64_decode($raw, true) ?: throw new StorageFailure('storage_invalid_record');
    }

    /** Use authenticated expiry as a cleanup hint. Reads still check the encrypted timestamp. */
    public function write(string $name, string $record, bool $expires): void
    {
        $end = $expires ? $this->cipher->open($name, $record)[1] : null;
        $this->remove($name);
        $this->db->run('INSERT INTO asterism_vault (slot,payload,expires) VALUES (?,?,?)', [
            $name, base64_encode($record), $end,
        ]);
    }

    /** Remove a record inside the current transaction. */
    public function remove(string $name): void
    {
        $this->db->run('DELETE FROM asterism_vault WHERE slot = ?', [$name]);
    }

    /** @return list<string> Only potentially expired records require a full read. */
    public function batch(int $limit): array
    {
        return $this->db->run("SELECT slot FROM asterism_vault WHERE expires <= ? LIMIT $limit", [
            $this->clock->now()->getTimestamp(),
        ])->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** Repair an incorrect cleanup hint without changing the authenticated record. */
    public function defer(string $name): void
    {
        $this->write($name, $this->read($name) ?? throw new StorageFailure('storage_invalid_record'), true);
    }

    /** @return list<string> The rotation command requires a stable set of identifiers. */
    public function all(): array
    {
        return $this->db->run('SELECT slot FROM asterism_vault')->fetchAll(\PDO::FETCH_COLUMN);
    }
}
