<?php

declare(strict_types=1);

namespace App\Account;

use App\Access\Principal;

/** Stable database identity. Private verifiers never enter the exported account view. */
final readonly class Account
{
    /**
     * @param list<string> $groups
     * @param list<string> $blocked
     */
    public function __construct(
        public string $id,
        public string $email,
        public string $role,
        public bool $verified,
        public bool $mustVerify,
        public ?string $external,
        public array $groups,
        public string $revision,
        public bool $hasKey,
        public bool $adminKey,
        #[\SensitiveParameter] private ?string $password,
        public array $blocked = [],
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(#[\SensitiveParameter] array $row): self
    {
        return new self(
            $row['id'],
            $row['email'],
            $row['user_role'],
            (bool) $row['verified'],
            (bool) $row['must_verify'],
            $row['external_id'],
            json_decode($row['membership'], true, flags: JSON_THROW_ON_ERROR),
            $row['revision'],
            null !== $row['api_hash'],
            (bool) $row['api_admin'],
            $row['password_hash'],
            json_decode($row['blocked'] ?? '[]', true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /** All entry points recheck activation and the verification requirement. */
    public function active(): bool
    {
        return 'inactive' !== $this->role && (!$this->mustVerify || $this->verified);
    }

    /** External claims supplement assigned groups only for the lifetime of an authenticated profile. */
    public function principal(#[\SensitiveParameter] ?Principal $profile = null): Principal
    {
        return new Principal(
            $this->id,
            $this->email,
            array_values(array_unique([...$this->groups, ...($profile->groups ?? [])])),
            'account',
            $profile->claims ?? [],
            $profile?->subjectToken,
            $profile?->expiresAt,
            blocked: $this->blocked,
        );
    }

    public function hasPassword(): bool
    {
        return null !== $this->password;
    }

    /** Avoid a fast path for an account without a password. */
    public function matches(#[\SensitiveParameter] string $password): bool
    {
        $valid = sodium_crypto_pwhash_str_verify($this->password ?? Accounts::DUMMY, $password);

        return $valid && null !== $this->password;
    }

    /** @return array<string,mixed> Safe for the administrator, including pending users. */
    public function summary(): array
    {
        return [
            'id' => $this->id, 'email' => $this->email, 'role' => $this->role, 'groups' => $this->groups,
            'verified' => $this->verified, 'pending' => $this->mustVerify && !$this->verified,
            'linked' => null !== $this->external, 'apiKey' => $this->hasKey, 'adminKey' => $this->adminKey,
        ];
    }
}
