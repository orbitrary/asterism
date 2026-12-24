<?php

declare(strict_types=1);

namespace App\OAuth;

use League\OAuth2\Server\Entities\UserEntityInterface;

/** League stores only a reference to the authenticated session in its encrypted credentials. */
final readonly class Session implements UserEntityInterface
{
    public function __construct(private string $id)
    {
    }

    public function getIdentifier(): string
    {
        return $this->id;
    }
}
