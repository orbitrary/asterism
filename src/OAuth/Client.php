<?php

declare(strict_types=1);

namespace App\OAuth;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/** A public client registered for this resource. */
final class Client implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    /** @param list<string> $redirects */
    public function __construct(string $id, string $name, array $redirects)
    {
        $this->identifier = $id;
        $this->name = $name;
        $this->redirectUri = $redirects;
    }
}
