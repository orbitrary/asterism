<?php

declare(strict_types=1);

namespace App\Credentials;

use League\OAuth2\Client\Grant\AbstractGrant;

/** RFC 8693 grant parameters for the League provider. */
final class ExchangeGrant extends AbstractGrant
{
    public const ACCESS = 'urn:ietf:params:oauth:token-type:access_token';

    protected function getName(): string
    {
        return 'urn:ietf:params:oauth:grant-type:token-exchange';
    }

    /** @return list<string> */
    protected function getRequiredRequestParameters(): array
    {
        return ['subject_token', 'subject_token_type', 'audience', 'requested_token_type'];
    }
}
