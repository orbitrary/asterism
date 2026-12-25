<?php

declare(strict_types=1);

namespace App\Identity;

use App\Access\Principal;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Ldap;
use Symfony\Component\Ldap\LdapInterface;

/**
 * Search with a read-only account, then bind with the exact returned DN over verified LDAPS.
 *
 * @phpstan-import-type Provider from \App\Configuration\SecuritySettings
 * @phpstan-type ConnectionOptions array{
 *     host: string, port: int, encryption: 'ssl', options: array{x_tls_require_cert: int, network_timeout: int}
 * }
 */
final readonly class LdapLogin
{
    /**
     * Create a new connection per operation.
     *
     * @param null|\Closure(string, ConnectionOptions): LdapInterface $connect
     */
    public function __construct(private ?\Closure $connect = null)
    {
    }

    /**
     * Probe only the read-only account. Do not query directory entries or test a user's password.
     *
     * @param Provider $config
     */
    public function checkBind(#[\SensitiveParameter] array $config): void
    {
        $this->connection($config);
    }

    /**
     * Reject empty passwords before LDAP can interpret a bind as anonymous.
     *
     * @param Provider $config
     */
    public function authenticate(
        #[\SensitiveParameter] array $config,
        #[\SensitiveParameter] string $username,
        #[\SensitiveParameter] string $password,
    ): Principal {
        if ('' === trim($username) || strlen($username) > 1024 || '' === $password || str_contains($password, "\0")) {
            throw new IdentityFailure();
        }

        return $this->lookup($config, $username, $password);
    }

    /**
     * Refresh by immutable attribute. No user password is available on this path.
     *
     * @param Provider $config
     */
    public function renew(#[\SensitiveParameter] array $config, string $subject): Principal
    {
        return $this->lookup($config, $subject, null);
    }

    /**
     * Require one directory match and never interpolate raw filter values.
     *
     * @param Provider $config
     */
    private function lookup(
        #[\SensitiveParameter] array $config,
        string $value,
        #[\SensitiveParameter] ?string $password,
    ): Principal {
        $config += ['subject' => 'entryUUID', 'username' => 'uid', 'groups' => 'memberOf'];
        $names = [$config['subject'], $config['username'], $config['groups'], ...($config['credentials'] ?? [])];
        $names = [...$names, ...self::mailFields($config)];
        foreach ($names as $name) {
            if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9-]*\z/', $name)) {
                throw new IdentityFailure();
            }
        }
        $ldap = $this->connection($config);
        $attribute = null === $password ? $config['subject'] : $config['username'];
        $escaped = $ldap->escape($value, '', LdapInterface::ESCAPE_FILTER);
        $entries = $ldap->query($config['base_dn'], "($attribute=$escaped)", [
            'filter' => array_values(array_unique($names)), 'maxItems' => 2, 'timeout' => 5,
        ])->execute()->toArray();
        if (1 !== count($entries) || '' === trim($entries[0]->getDn())) {
            throw new IdentityFailure();
        }
        if (null !== $password) {
            $ldap->bind($entries[0]->getDn(), $password);
        }

        return $this->profile($config, $entries[0]);
    }

    /**
     * Symfony applies the TLS certificate requirement before opening the connection.
     *
     * @param Provider $config
     */
    private function connection(#[\SensitiveParameter] array $config): LdapInterface
    {
        if (
            'ldap' !== $config['type'] || !filter_var($config['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || '' === trim($config['bind_dn']) || '' === $config['bind_password']
        ) {
            throw new IdentityFailure();
        }
        $ldap = ($this->connect ?? Ldap::create(...))('ext_ldap', [
            'host' => $config['host'], 'port' => $config['port'] ?? 636, 'encryption' => 'ssl',
            'options' => ['x_tls_require_cert' => LDAP_OPT_X_TLS_DEMAND, 'network_timeout' => 5],
        ]);
        $ldap->bind($config['bind_dn'], $config['bind_password']);

        return $ldap;
    }

    /**
     * @param Provider $config
     * @return list<string> Request only explicitly selected verification attributes.
     */
    private static function mailFields(array $config): array
    {
        return array_values(array_filter([$config['mail'] ?? '', $config['verified'] ?? '']));
    }

    /**
     * LDAP can return many values per attribute. Only group membership may be a list.
     *
     * @param Provider $config
     */
    private function profile(#[\SensitiveParameter] array $config, Entry $entry): Principal
    {
        $fields = [$config['groups'] => $entry->getAttribute($config['groups'], false) ?? []];
        $names = [$config['subject'], $config['username'], ...($config['credentials'] ?? [])];
        foreach ([...$names, ...self::mailFields($config)] as $name) {
            $values = $entry->getAttribute($name, false);
            if (null === $values && $name !== $config['subject'] && $name !== $config['username']) {
                continue;
            }
            if (1 !== count($values ?? [])) {
                throw new IdentityFailure();
            }
            $fields[$name] = $values[0];
        }

        return Profile::principal($config, $fields);
    }
}
