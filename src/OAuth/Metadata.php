<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Configuration\SecuritySettings;

/** Advertise only the supported grants and the configured public origin. */
final class Metadata
{
    /**
     * Protected-resource discovery is available at the root and for the /mcp path.
     *
     * @return array{
     *     resource: string, resource_name: string, authorization_servers: list<?string>,
     *     bearer_methods_supported: list<string>, scopes_supported: list<string>
     * }
     */
    public static function resource(SecuritySettings $settings): array
    {
        return [
            'resource' => $settings->resource(),
            'resource_name' => 'Asterism',
            'authorization_servers' => [$settings->origin],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => [Scope::Mcp->value],
        ];
    }

    /**
     * All clients use S256 with a public authorization code grant.
     *
     * @return array<string, string|bool|list<string>>
     */
    public static function server(string $origin): array
    {
        return [
            'issuer' => $origin,
            'authorization_endpoint' => $origin . '/oauth/authorize',
            'token_endpoint' => $origin . '/oauth/token',
            'registration_endpoint' => $origin . '/oauth/register',
            'revocation_endpoint' => $origin . '/oauth/revoke',
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => Registration::GRANTS,
            'scopes_supported' => [Scope::Mcp->value],
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ];
    }
}
