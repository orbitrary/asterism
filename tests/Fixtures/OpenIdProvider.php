<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Identity\ProviderHttp;
use Firebase\JWT\JWT;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/** Signed, in-process OIDC exchanges for the documented example. No external network or keys. */
final class OpenIdProvider
{
    private const ISSUER = 'https://id.example.org/application/o/asterism/';
    private const METADATA = [
        'issuer' => self::ISSUER, 'authorization_endpoint' => 'https://id.example.org/authorize',
        'token_endpoint' => 'https://id.example.org/token', 'jwks_uri' => 'https://id.example.org/keys',
        'userinfo_endpoint' => 'https://id.example.org/userinfo',
    ];

    public readonly MockHandler $responses;
    public readonly ProviderHttp $http;

    public function __construct()
    {
        $this->responses = new MockHandler([self::json(self::METADATA)]);
        $this->http = new ProviderHttp(HandlerStack::create($this->responses));
    }

    /** Return a signed ID token, a verified subject and one dedicated upstream claim. */
    public function authorize(
        string $nonce,
        bool $dedicated = true,
        ?string $email = null,
        string $groupClaim = 'groups',
    ): void {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $public = openssl_pkey_get_details($key)['rsa'];
        $id = JWT::encode([
            'sub' => 'alex-1', 'iss' => self::ISSUER, 'aud' => 'asterism', 'iat' => time(),
            'exp' => time() + 300, 'nonce' => $nonce,
        ], $key, 'RS256', 'one');
        $this->responses->append(
            self::json(self::METADATA),
            self::json([
                'access_token' => 'identity-token',
                'token_type' => 'Bearer',
                'id_token' => $id,
                'expires_in' => 3600,
            ]),
            self::json(['keys' => [[
                'kty' => 'RSA', 'use' => 'sig', 'kid' => 'one',
                'n' => JWT::urlsafeB64Encode($public['n']), 'e' => JWT::urlsafeB64Encode($public['e']),
            ]]]),
            self::json(['sub' => 'alex-1', 'preferred_username' => 'alex', $groupClaim => ['developers']]
                + ($dedicated ? ['weather_key' => 'weather-secret'] : [])
                + ($email ? ['email' => $email, 'email_verified' => true] : [])),
        );
    }

    /** Simulate a provider that implements authorization code but has no exchange endpoint support. */
    public function unsupportedExchange(): void
    {
        $this->responses->append(new Response(
            400,
            ['Content-Type' => 'application/json'],
            '{"error":"unsupported_grant_type"}',
        ));
    }

    /** A later UserInfo request sees a revoked group and no dedicated token. */
    public function revokeGroup(): void
    {
        $this->responses->append(self::json(self::METADATA), self::json(['sub' => 'alex-1', 'groups' => []]));
    }

    /**
     * Produce a synthetic JSON provider response.
     *
     * @param array<string, string|int|bool|list<string|array<string, string>>> $data
     */
    private static function json(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }
}
