<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Storage\Vault;
use Defuse\Crypto\Key;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;

/**
 * Delegate the downstream public-client grants to League. Each invocation gets fresh repository state.
 *
 * @phpstan-type TokenResponse array{
 *     access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string
 * }
 */
final readonly class Server
{
    private GrantStore $grants;

    public function __construct(private Vault $vault)
    {
        $this->grants = new GrantStore($vault);
    }

    /**
     * Reject an untrusted callback or unsupported request before asking anyone to log in.
     *
     * @param array<string, mixed> $query
     */
    public function validate(#[\SensitiveParameter] array $query, string $resource): void
    {
        $this->authorization($query, $resource);
    }

    /**
     * Revalidate after consent and return a redirect to the registered callback only.
     *
     * @param array<string, string> $query
     */
    public function complete(
        #[\SensitiveParameter] array $query,
        string $resource,
        #[\SensitiveParameter] string $sessionId,
        bool $approved,
        ?string $issuer = null,
    ): string {
        [$server, $request, $key, $tokens] = $this->authorization($query, $resource);
        if ($approved && '' === $sessionId) {
            throw new OAuthFailure('invalid_request');
        }
        $request->setUser(new Session($sessionId));
        $request->setAuthorizationApproved($approved);
        try {
            $response = $server->completeAuthorizationRequest($request, new Response());
        } catch (OAuthServerException $error) {
            if ('access_denied' !== $error->getErrorType()) {
                throw new OAuthFailure($error->getErrorType());
            }
            $response = $error->generateHttpResponse(new Response());
        }
        $location = $response->getHeaderLine('Location');
        if ($approved) {
            // Read only League's appended parameters, independent of any query already on the callback.
            parse_str(substr($location, strlen($query['redirect_uri']) + 1), $params);
            $this->grants->authorize($params['code'], $query, $sessionId, $key, $tokens);
        }

        return null === $issuer ? $location : $location . '&iss=' . rawurlencode($issuer);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{AuthorizationServer, AuthorizationRequestInterface, Key, Tokens}
     */
    private function authorization(#[\SensitiveParameter] array $query, string $resource): array
    {
        $registry = Registry::forRequest($this->vault, $query, $resource);
        $registry->requireCallback($query['redirect_uri'] ?? null);
        if ('code' !== ($query['response_type'] ?? null)) {
            throw new OAuthFailure('unsupported_response_type');
        }
        if (
            'query' !== ($query['response_mode'] ?? 'query') || '' === ($query['state'] ?? '')
            || 'S256' !== ($query['code_challenge_method'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $query['code_challenge'] ?? '')
        ) {
            throw new OAuthFailure('invalid_request');
        }

        $key = Key::createNewRandomKey();
        $tokens = new Tokens();
        $server = $this->league($registry, $tokens, $key);
        try {
            $request = $server->validateAuthorizationRequest((new ServerRequest('GET', '/'))->withQueryParams($query));
        } catch (OAuthServerException $error) {
            throw new OAuthFailure($error->getErrorType());
        }

        return [$server, $request, $key, $tokens];
    }

    /**
     * @param array<string, string> $form
     * @return TokenResponse
     */
    public function token(#[\SensitiveParameter] array $form, string $resource): array
    {
        $registry = Registry::forRequest($this->vault, $form, $resource);
        if ('authorization_code' === ($form['grant_type'] ?? null)) {
            $registry->requireCallback($form['redirect_uri'] ?? null);
        } elseif ('refresh_token' !== ($form['grant_type'] ?? null)) {
            throw new OAuthFailure('unsupported_grant_type');
        }

        return $this->grants->exchange($form, function (Tokens $tokens, Key $key) use ($form, $registry): array {
            $server = $this->league($registry, $tokens, $key);
            $request = (new ServerRequest('POST', '/'))->withParsedBody($form);
            try {
                $response = $server->respondToAccessTokenRequest($request, new Response());
            } catch (OAuthServerException $error) {
                throw new OAuthFailure($error->getErrorType());
            }

            return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)
                + ['scope' => Scope::Mcp->value];
        });
    }

    /** Return the login reference only. The caller must still check that the session is current. */
    public function session(#[\SensitiveParameter] string $token, string $resource): ?string
    {
        return $this->grants->session($token, $resource);
    }

    /** Revoke the current grant for a matching client without exposing whether it exists. */
    public function revoke(#[\SensitiveParameter] string $token, string $clientId): void
    {
        $this->grants->revoke($token, $clientId);
    }

    /** Use a separate Defuse key per grant. Vault protects it across master-key rotation. */
    private function league(Registry $registry, Tokens $tokens, #[\SensitiveParameter] Key $key): AuthorizationServer
    {
        $server = new AuthorizationServer($registry, $tokens, $registry, new NoSigningKey(), $key);
        $server->setDefaultScope(Scope::Mcp->value);
        $code = new AuthCodeGrant($tokens, $tokens, new \DateInterval('PT2M'));
        foreach ([$code, new RefreshTokenGrant($tokens)] as $grant) {
            $grant->setRefreshTokenTTL(new \DateInterval('PT8H'));
            $server->enableGrantType($grant, new \DateInterval('PT5M'));
        }

        return $server;
    }
}
