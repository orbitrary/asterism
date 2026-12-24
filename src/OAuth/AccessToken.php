<?php

declare(strict_types=1);

namespace App\OAuth;

use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/** Serialize League's random identifier as an opaque bearer. Store only its digest. */
final class AccessToken implements AccessTokenEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;

    /** League initializes every access token with a signing key. Opaque identifiers need no signature. */
    public function setPrivateKey(CryptKeyInterface $privateKey): void
    {
    }

    public function toString(): string
    {
        return $this->getIdentifier();
    }
}
