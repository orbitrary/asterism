<?php

declare(strict_types=1);

namespace App\Access;

/** A request identity. Only explicitly mapped fields may reach clients. */
final readonly class Principal
{
    /**
     * @param list<string> $groups
     * @param list<string> $blocked Personal restrictions only remove access.
     * @param array<string, string> $claims Only allowlisted upstream credentials.
     */
    public function __construct(
        public string $id,
        public string $username,
        public array $groups,
        public string $issuer = 'local',
        #[\SensitiveParameter] public array $claims = [],
        #[\SensitiveParameter] public ?string $subjectToken = null,
        public ?int $expiresAt = null,
        public ?string $email = null,
        public bool $verified = false,
        public array $blocked = [],
    ) {
    }

    /** Separate durable ownership by issuer and immutable subject. */
    public function key(): string
    {
        return hash('sha256', 'local' === $this->issuer ? 'local:' . $this->id : serialize([$this->issuer, $this->id]));
    }
}
