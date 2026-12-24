<?php

declare(strict_types=1);

namespace App\OAuth;

/** A public OAuth error code without any request, grant or client details. */
final class OAuthFailure extends \RuntimeException
{
}
