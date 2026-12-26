<?php

declare(strict_types=1);

namespace App\Confirmation;

use App\Account\Accounts;
use App\Storage\StorageFailure;
use App\Storage\Vault;

/** Per-owner confirmation passwords. Only the verifier and an independent revision survive issuance. */
final readonly class Passwords
{
    private const STORE = 'confirmation-password';
    private const ID_PATTERN = '/\A[a-f0-9]{64}\z/';

    public function __construct(private Vault $vault, private ?Accounts $accounts = null)
    {
    }

    /** Return the live revision to invalidate browser proofs and decisions after a reset or revocation. */
    public function current(string $id): ?string
    {
        $account = $this->accounts?->find('owner_key', $id);
        if ($account) {
            return $account->active() ? $account->revision : null;
        }

        return $this->record($id)['revision'] ?? null;
    }

    /** Verify outside the vault lock. Spend comparable work for a missing owner and a wrong password. */
    public function verify(string $id, #[\SensitiveParameter] string $password): ?string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $password)) {
            return null;
        }
        $record = $this->record($id);
        if (null === $record) {
            self::hash($password);

            return null;
        }
        try {
            $valid = sodium_crypto_pwhash_str_verify($record['hash'], $password);
        } catch (\SodiumException) {
            throw new StorageFailure('storage_invalid_record');
        }

        return $valid && $record['revision'] === $this->current($id) ? $record['revision'] : null;
    }

    /** Issue a password once. A repeated command cannot replace the existing credential. */
    public function issue(string $id): string
    {
        return $this->store($id, false);
    }

    /** Replace a lost password and invalidate all references to the previous revision. */
    public function reset(string $id): string
    {
        return $this->store($id, true);
    }

    /** Remove the verifier. A later issue always creates a new revision. */
    public function revoke(string $id): void
    {
        self::validateId($id);
        if (null === $this->vault->pull(self::STORE, $id)) {
            throw new \DomainException('This user has no confirmation password.');
        }
    }

    /** Compute the verifier before taking the shared lock. Check existence and publish under one lock. */
    private function store(string $id, bool $replace): string
    {
        self::validateId($id);
        try {
            $password = bin2hex(random_bytes(16));
            $revision = bin2hex(random_bytes(16));
        } catch (\Random\RandomException) {
            throw new StorageFailure('password_generation_failed');
        }
        $hash = self::hash($password);
        $this->vault->locked($id, function () use ($id, $replace, $hash, $revision) {
            if ($replace !== (null !== $this->current($id))) {
                throw new \DomainException($replace
                    ? 'This user has no confirmation password.'
                    : 'A confirmation password already exists. Use asterism:password:reset to replace it.');
            }
            $this->vault->put(self::STORE, $id, ['hash' => $hash, 'revision' => $revision]);
        });

        return $password;
    }

    /** @return array{hash: string, revision: string}|null Reject corrupt records before using their revision. */
    private function record(string $id): ?array
    {
        if (!preg_match(self::ID_PATTERN, $id)) {
            return null;
        }
        $record = $this->vault->get(self::STORE, $id);
        if (null === $record) {
            return null;
        }
        if (
            !is_string($record['hash'] ?? null)
            || !is_string($record['revision'] ?? null)
            || !preg_match('/\A[a-f0-9]{32}\z/', $record['revision'])
        ) {
            throw new StorageFailure('storage_invalid_record');
        }

        return $record;
    }

    /** Only the opaque identity in the confirmation request can identify the password owner. */
    private static function validateId(string $id): void
    {
        if (!preg_match(self::ID_PATTERN, $id)) {
            throw new \DomainException('Use the 64-character user ID from the Asterism confirmation request.');
        }
    }

    /** Use libsodium's salted password verifier with its interactive cost settings. */
    private static function hash(#[\SensitiveParameter] string $password): string
    {
        try {
            return sodium_crypto_pwhash_str(
                $password,
                SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE
            );
        } catch (\SodiumException) {
            throw new StorageFailure('password_generation_failed');
        }
    }
}
