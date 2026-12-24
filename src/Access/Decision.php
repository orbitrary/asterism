<?php

declare(strict_types=1);

namespace App\Access;

/** Only permit allows immediate execution. Confirm routes the caller through user approval. */
enum Decision: string
{
    case Permit = 'permit';
    case Confirm = 'confirm';
    case Hold = 'hold';
    case Deny = 'deny';
    case Hidden = 'hidden';

    /** Whether the caller can request a call, including an approval challenge. */
    public function callable(): bool
    {
        return self::Permit === $this || self::Confirm === $this;
    }

    /** Whether the caller can inspect this entry directly. */
    public function visible(): bool
    {
        return $this->callable() || self::Hold === $this;
    }

    /** Explain visible restrictions consistently in the catalog and assistant recommendations. */
    public function reason(): ?string
    {
        return match ($this) {
            self::Hold => 'Awaiting approval.',
            self::Confirm => 'User confirmation is required in the Asterism browser form.',
            default => null,
        };
    }
}
