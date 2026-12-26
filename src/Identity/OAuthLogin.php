<?php

declare(strict_types=1);

namespace App\Identity;

use App\Access\Principal;
use League\OAuth2\Client\OptionProvider\HttpBasicAuthOptionProvider;
use League\OAuth2\Client\Provider\GenericProvider;

/**
 * Use a fresh League provider per authorization request. Do not retain tokens between calls.
 *
 * @phpstan-import-type Provider from \App\Configuration\SecuritySettings
 * @phpstan-type Endpoints array{
 *     authorization_endpoint: string, token_endpoint: string, userinfo_endpoint: string,
 *     jwks_uri?: string, basic?: bool
 * }
 */
final readonly class OAuthLogin
{
    public function __construct(private ProviderHttp $http, private OpenId $openId)
    {
    }

    /**
     * @param Provider $config
     * @return array{url: string, context: array<string, string>}
     */
    public function begin(#[\SensitiveParameter] array $config, string $callback, string $state): array
    {
        if (empty($state)) {
            throw new IdentityFailure();
        }
        $endpoints = $this->endpoints($config);
        $provider = $this->provider($config, $callback, $endpoints);
        $parameters = ['state' => $state, 'approval_prompt' => null];
        $context = ['binding' => $this->binding($config, $callback, $endpoints)];
        if ('oidc' === $config['type']) {
            $parameters['nonce'] = $context['nonce'] = bin2hex(random_bytes(32));
        }
        $url = $provider->getAuthorizationUrl($parameters);
        $context['verifier'] = $provider->getPkceCode();

        return ['url' => $url, 'context' => $context];
    }

    /**
     * Redeem one code and compare the signed OIDC subject with the UserInfo subject.
     *
     * @param Provider $config
     * @param array<string, string> $context
     */
    public function finish(
        #[\SensitiveParameter] array $config,
        string $callback,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] array $context,
    ): Principal {
        $endpoints = $this->endpoints($config);
        if (
            '' === $code || strlen($code) > 16384 || !is_string($context['verifier'] ?? null)
            || !preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $context['verifier'])
            || ($context['binding'] ?? null) !== $this->binding($config, $callback, $endpoints)
        ) {
            throw new IdentityFailure();
        }
        $provider = $this->provider($config, $callback, $endpoints);
        $provider->setPkceCode($context['verifier']);
        $token = $provider->getAccessToken('authorization_code', ['code' => $code]);
        $values = $token->getValues();
        if ('bearer' !== strtolower($values['token_type'] ?? '')) {
            throw new IdentityFailure();
        }
        $identity = 'oidc' === $config['type'] ? $this->openId->identity(
            $config,
            $endpoints['jwks_uri'],
            $values['id_token'] ?? '',
            $context['nonce'] ?? '',
            $token->getToken(),
        ) : null;

        return $this->profile(
            $config,
            $endpoints,
            $token->getToken(),
            $token->getExpires(),
            $identity['subject'] ?? null,
            $identity['verifiedEmail'] ?? null,
            $identity['groupClaim'] ?? [],
        );
    }

    /**
     * Read current fields from the provider. Never fall back to an old ID token or cached groups.
     *
     * @param Provider $config
     */
    public function renew(#[\SensitiveParameter] array $config, #[\SensitiveParameter] Principal $identity): Principal
    {
        return $this->profile(
            $config,
            $this->endpoints($config),
            $identity->subjectToken ?? '',
            $identity->expiresAt,
            $identity->id,
        );
    }

    /**
     * Only the provider's bearer token can reach the trusted identity endpoint.
     *
     * @param Provider $config
     * @param Endpoints $endpoints
     * @param array<string,mixed> $groupClaim Signed group field from this login only.
     */
    private function profile(
        #[\SensitiveParameter] array $config,
        array $endpoints,
        #[\SensitiveParameter] string $token,
        ?int $expires,
        ?string $subject,
        ?string $verifiedEmail = null,
        #[\SensitiveParameter] array $groupClaim = [],
    ): Principal {
        if (
            ($expires ?? PHP_INT_MAX) <= time() || strlen($token) > 16384
            || !preg_match('#\A[A-Za-z0-9._~+/-]+=*\z#', $token)
        ) {
            throw new IdentityFailure();
        }
        $fields = $this->http->read($endpoints['userinfo_endpoint'], $token);
        if ('oidc' === $config['type']) {
            if (($fields['sub'] ?? null) !== $subject) {
                throw new IdentityFailure();
            }
            // An empty UserInfo list revokes membership. An explicit null is malformed.
            $fields += $groupClaim;
            $group = $config['groups'] ?? 'groups';
            if (array_key_exists($group, $fields) && null === $fields[$group]) {
                throw new IdentityFailure();
            }
        }

        if (
            null !== $verifiedEmail && !array_key_exists('email_verified', $fields)
            && ($fields['email'] ?? null) === $verifiedEmail
        ) {
            $fields['email_verified'] = true;
        }

        return Profile::principal($config, $fields, $token, $expires);
    }

    /**
     * An OAuth-only deployment pins all provider endpoints in operator configuration.
     *
     * @param Provider $config
     * @return Endpoints
     */
    private function endpoints(#[\SensitiveParameter] array $config): array
    {
        if ('oidc' === $config['type']) {
            return $this->openId->discover($config);
        }
        if ('oauth' !== $config['type']) {
            throw new IdentityFailure();
        }
        ProviderHttp::origin($config['issuer']);
        $endpoints = [];
        foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $name) {
            ProviderHttp::origin($config[$name]);
            $endpoints[$name] = $config[$name];
        }

        return $endpoints;
    }

    /**
     * Bind pending logins to the original client, provider and endpoint set.
     *
     * @param Provider $config
     * @param Endpoints $endpoints
     */
    private function binding(#[\SensitiveParameter] array $config, string $callback, array $endpoints): string
    {
        return hash('sha256', serialize([Profile::issuer($config), $config['client_id'], $callback, $endpoints]));
    }

    /**
     * Request S256 for every flow and use the registered confidential client to exchange codes.
     *
     * @param Provider $config
     * @param Endpoints $endpoints
     */
    private function provider(#[\SensitiveParameter] array $config, string $callback, array $endpoints): GenericProvider
    {
        ProviderHttp::origin($callback);
        $options = ['httpClient' => $this->http->client];
        if ($endpoints['basic'] ?? false) {
            $options['optionProvider'] = new HttpBasicAuthOptionProvider();
        }
        $scopes = 'oidc' === $config['type']
            ? array_unique(['openid', ...($config['scopes'] ?? ['profile'])])
            : ($config['scopes'] ?? []);

        return new GenericProvider([
            'clientId' => $config['client_id'], 'clientSecret' => $config['client_secret'],
            'redirectUri' => $callback, 'pkceMethod' => GenericProvider::PKCE_METHOD_S256,
            'scopes' => $scopes, 'scopeSeparator' => ' ',
            'urlAuthorize' => $endpoints['authorization_endpoint'],
            'urlAccessToken' => $endpoints['token_endpoint'],
            'urlResourceOwnerDetails' => $endpoints['userinfo_endpoint'],
        ], $options);
    }
}
