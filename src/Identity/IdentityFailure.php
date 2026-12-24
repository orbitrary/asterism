<?php

declare(strict_types=1);

namespace App\Identity;

/** A public error code without the provider's error body, exception or credentials. */
final class IdentityFailure extends \RuntimeException
{
    /** A failed renewal always requires an interactive login. */
    public function __construct(bool $renewal = false)
    {
        parent::__construct($renewal ? 'login_required' : 'authentication_failed');
    }
}
