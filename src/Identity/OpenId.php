<?php

declare(strict_types=1);

namespace App\Identity;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

/**
 * Resolve trusted OpenID endpoints and verify ID tokens for one registered RS256 client.
 *
 * @phpstan-import-type Provider from \App\Configuration\SecuritySettings
 */
final readonly class OpenId
{
    public function __construct(private ProviderHttp $http)
    {
    }

    /**
     * Validate discovery metadata and fetch the trusted verification keys without starting a login.
     *
     * @param Provider $config
     */
    public function checkMetadata(#[\SensitiveParameter] array $config): void
    {
        $this->keys($this->discover($config)['jwks_uri']);
    }

    /**
     * Pin every discovered endpoint before sending a code, secret or bearer token.
     *
     * @param Provider $config
     * @return array{
     *     authorization_endpoint: string, token_endpoint: string, userinfo_endpoint: string,
     *     jwks_uri: string, basic: bool
     * }
     */
    public function discover(#[\SensitiveParameter] array $config): array
    {
        $trusted = array_map(ProviderHttp::origin(...), [$config['issuer'], ...($config['trusted_origins'] ?? [])]);
        $metadata = $this->http->read(rtrim($config['issuer'], '/') . '/.well-known/openid-configuration');
        if (
            ($metadata['issuer'] ?? null) !== $config['issuer']
            || !in_array('S256', $metadata['code_challenge_methods_supported'] ?? ['S256'], true)
            || !in_array('RS256', $metadata['id_token_signing_alg_values_supported'] ?? ['RS256'], true)
        ) {
            throw new IdentityFailure();
        }
        $endpoints = [];
        foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri'] as $name) {
            if (!isset($metadata[$name]) || !in_array(ProviderHttp::origin($metadata[$name]), $trusted, true)) {
                throw new IdentityFailure();
            }
            $endpoints[$name] = $metadata[$name];
        }
        $methods = $metadata['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
        if (!in_array('client_secret_basic', $methods, true) && !in_array('client_secret_post', $methods, true)) {
            throw new IdentityFailure();
        }
        $endpoints['basic'] = in_array('client_secret_basic', $methods, true);

        return $endpoints;
    }

    /**
     * Check the signed identity and bind it to this login, client and access token.
     *
     * @param Provider $config
     * @return array{subject:string, verifiedEmail:?string, groupClaim:array<string,mixed>}
     *     Only the configured group field may supplement UserInfo for the same subject.
     */
    public function identity(
        #[\SensitiveParameter] array $config,
        string $jwks,
        #[\SensitiveParameter] string $idToken,
        #[\SensitiveParameter] string $nonce,
        #[\SensitiveParameter] string $accessToken,
    ): array {
        $headers = new \stdClass();
        $claims = JWT::decode($idToken, $this->keys($jwks), $headers);
        $client = $config['client_id'];
        if (
            isset($headers->crit) || ($claims->iss ?? null) !== $config['issuer']
            || !in_array($claims->aud ?? null, [$client, [$client]], true)
            || property_exists($claims, 'azp') && $claims->azp !== $client
            || !is_int($claims->exp ?? null) || !is_int($claims->iat ?? null)
            || $claims->iat > time() || $claims->exp <= time()
            || !is_string($claims->nonce ?? null) || '' === $nonce || !hash_equals($nonce, $claims->nonce)
            || !is_string($claims->sub ?? null) || '' === $claims->sub || strlen($claims->sub) > 255
        ) {
            throw new IdentityFailure();
        }
        if (property_exists($claims, 'at_hash')) {
            $expected = JWT::urlsafeB64Encode(substr(hash('sha256', $accessToken, true), 0, 16));
            if (!is_string($claims->at_hash) || !hash_equals($expected, $claims->at_hash)) {
                throw new IdentityFailure();
            }
        }

        $group = $config['groups'] ?? 'groups';

        return [
            'subject' => $claims->sub,
            'verifiedEmail' => true === ($claims->email_verified ?? null) && is_string($claims->email ?? null)
                ? $claims->email : null,
            'groupClaim' => property_exists($claims, $group) ? [$group => $claims->$group] : [],
        ];
    }

    /**
     * Refresh the published keys on each login. Never use an embedded key or a symmetric secret.
     *
     * @return array<string, \Firebase\JWT\Key>
     */
    private function keys(string $url): array
    {
        $keys = $this->http->read($url)['keys'] ?? null;
        if (!is_array($keys) || count($keys) > 64) {
            throw new IdentityFailure();
        }
        $signing = [];
        foreach ($keys as $key) {
            if (
                'RSA' !== ($key->kty ?? null) || 'sig' !== ($key->use ?? 'sig')
                || 'RS256' !== ($key->alg ?? 'RS256') || !in_array('verify', $key->key_ops ?? ['verify'], true)
            ) {
                continue;
            }
            if (!is_string($key->kid ?? null) || '' === $key->kid || isset($signing[$key->kid])) {
                throw new IdentityFailure();
            }
            $signing[$key->kid] = (array) $key;
        }

        return JWK::parseKeySet(['keys' => $signing], 'RS256');
    }
}
