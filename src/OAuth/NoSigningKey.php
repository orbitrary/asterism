<?php

declare(strict_types=1);

namespace App\OAuth;

use League\OAuth2\Server\CryptKeyInterface;

/** League requires a key argument even for opaque tokens. Fail closed if JWT signing is ever requested. */
final class NoSigningKey implements CryptKeyInterface
{
    public function getKeyPath(): never
    {
        throw new \LogicException('JWT signing is disabled.');
    }

    public function getPassPhrase(): never
    {
        throw new \LogicException('JWT signing is disabled.');
    }

    public function getKeyContents(): never
    {
        throw new \LogicException('JWT signing is disabled.');
    }
}
