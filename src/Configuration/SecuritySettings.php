<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Storage\Vault;

/**
 * Security options resolved on every load. These values never enter the YAML cache.
 *
 * @phpstan-type Provider array{
 *     type: 'oidc'|'oauth'|'ldap', issuer?: string, subject?: string, username?: string, groups?: string,
 *     credentials?: list<string>, client_id?: string, client_secret?: string, scopes?: list<string>,
 *     trusted_origins?: list<string>, authorization_endpoint?: string, token_endpoint?: string,
 *     userinfo_endpoint?: string, host?: string, port?: int, base_dn?: string, bind_dn?: string,
 *     bind_password?: string, mail?: string, verified?: string
 * }
 * @phpstan-type Exchange array{endpoint: string, client_id: string, client_secret: string}
 */
final readonly class SecuritySettings
{
    /**
     * @param Provider|null $provider
     * @param Exchange|null $exchange
     * @param list<string> $redirectHosts
     */
    public function __construct(
        public ?string $origin = null,
        #[\SensitiveParameter] public ?array $provider = null,
        #[\SensitiveParameter] public ?array $exchange = null,
        public array $redirectHosts = [],
        public int $ttl = 60,
        public bool $accounts = false,
    ) {
    }

    /** Local accounts also support OAuth once a fixed public origin is set. */
    public function enabled(): bool
    {
        return null !== $this->origin && ($this->accounts || null !== $this->provider);
    }

    /** @param array<string,string>|null $values Managed deployment settings. */
    public static function fromConfig(
        ?\stdClass $settings,
        ?Vault $vault,
        ?string $defaultUri = null,
        #[\SensitiveParameter] ?array $values = null,
    ): self {
        $origin = self::publicOrigin($defaultUri, $settings->public_url ?? null);
        if (!isset($settings->oauth)) {
            return new self(
                $origin,
                redirectHosts: RuntimeSettings::hosts($values['ASTERISM_REDIRECT_HOSTS'] ?? ''),
                accounts: null !== $values,
            );
        }
        if (!$origin || !$vault?->configured()) {
            throw new InvalidConfiguration('OAuth requires DEFAULT_URI or settings.public_url and a configured vault.');
        }
        $oauth = $settings->oauth;
        $provider = self::resolve($oauth->provider, $values ?? []);
        if (null !== $values && 'ldap' === $provider['type']) {
            $provider['mail'] = $values['LDAP_MAIL'] ?? 'mail';
            $provider['verified'] = $values['LDAP_VERIFIED'] ?? '';
        }
        if (null !== $values && 'oidc' === $provider['type']) {
            $provider['scopes'] = array_values(array_unique([...($provider['scopes'] ?? ['profile']), 'email']));
        }
        self::validateMapping($provider);
        if (
            'ldap' === $provider['type']
            && (!extension_loaded('ldap') || !class_exists(\Symfony\Component\Ldap\Ldap::class))
        ) {
            throw new InvalidConfiguration('The LDAP provider requires symfony/ldap and ext-ldap.');
        }

        return new self(
            $origin,
            $provider,
            isset($oauth->exchange) ? self::resolve($oauth->exchange) : null,
            array_map('strtolower', $oauth->redirect_hosts ?? []),
            (int) ($oauth->claims_ttl ?? 60),
            null !== $values,
        );
    }

    /** Match Symfony's request origin format, including its omission of the default HTTPS port. */
    private static function publicOrigin(?string $env, ?string $yaml): ?string
    {
        $url = null === $env || '' === $env ? $yaml : $env;
        if (null === $url) {
            return null;
        }

        if (
            strlen($url) > 2048 || !preg_match('/\Ahttps:\/\/([a-zA-Z0-9.-]+)(?::([0-9]{1,5}))?\z/', $url, $parts)
            || !filter_var($url, FILTER_VALIDATE_URL) || 0 === (int) ($parts[2] ?? 443)
        ) {
            throw new InvalidConfiguration(
                'Invalid security endpoint. Use an HTTPS origin for DEFAULT_URI or settings.public_url.'
            );
        }

        $port = (int) ($parts[2] ?? 443);

        return 'https://' . strtolower($parts[1]) . (443 === $port ? '' : ':' . $port);
    }

    /** A provider or mapping change invalidates prior sessions and pending login requests. */
    public function version(): string
    {
        return hash('sha256', serialize($this));
    }

    /** Both transports expose the same protected gateway resource. */
    public function resource(): string
    {
        return $this->origin . '/mcp';
    }

    /**
     * Profile data is public to the caller. A credential must never populate one of those fields.
     *
     * @param Provider $provider
     */
    private static function validateMapping(#[\SensitiveParameter] array $provider): void
    {
        $ldap = 'ldap' === $provider['type'];
        $public = [
            $provider['subject'] ?? ($ldap ? 'entryUUID' : 'sub'),
            $provider['username'] ?? ($ldap ? 'uid' : 'preferred_username'),
            $provider['groups'] ?? ($ldap ? 'memberOf' : 'groups'),
        ];
        $public[] = $provider['mail'] ?? 'email';
        $public[] = $provider['verified'] ?? 'email_verified';
        $private = $provider['credentials'] ?? [];
        if ($ldap) {
            $public = array_map('strtolower', $public);
            $private = array_map('strtolower', $private);
        }
        if (array_intersect($public, $private)) {
            throw new InvalidConfiguration('Credential fields cannot be used for identity or group mapping.');
        }
    }

    /**
     * Check pinned endpoints and resolve only secret-bearing fields.
     *
     * @param array<string,string> $values
     * @return Provider|Exchange
     */
    private static function resolve(\stdClass $node, #[\SensitiveParameter] array $values = []): array
    {
        $config = (array) $node;
        foreach (['client_secret', 'bind_password'] as $key) {
            if (isset($config[$key])) {
                $config[$key] = Environment::secret($config[$key], $values);
            }
        }
        foreach (['issuer', 'endpoint', 'authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $key) {
            if (isset($config[$key]) && 'ldap' !== ($config['type'] ?? null)) {
                self::url($config[$key]);
            }
        }
        foreach ($config['trusted_origins'] ?? [] as $url) {
            self::url($url);
        }

        return $config;
    }

    /** Provider URLs have no credentials, query, backslashes or fragment. */
    private static function url(string $url): void
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://') || strpbrk($url, "\\@?#")) {
            throw new InvalidConfiguration('Invalid security endpoint. Use a fixed HTTPS URL.');
        }
    }
}
