<?php

declare(strict_types=1);

namespace App\OAuth;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;

/** The gateway has one scope. Group checks still apply to every tool. */
enum Scope: string implements ScopeEntityInterface
{
    use ScopeTrait;

    case Mcp = 'mcp';

    public function getIdentifier(): string
    {
        return $this->value;
    }
}
