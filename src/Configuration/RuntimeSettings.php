<?php

declare(strict_types=1);

namespace App\Configuration;

/** Overlay managed fields on the installed profile without exposing resolved secrets to configuration authors. */
final class RuntimeSettings
{
    /** @param array<string,string> $values */
    public static function apply(\stdClass $settings, #[\SensitiveParameter] array $values): \stdClass
    {
        $settings = clone $settings;
        if (isset($values['ASTERISM_POLICY'])) {
            $settings->policy = $values['ASTERISM_POLICY'];
        }
        if (!empty($values['ASTERISM_UPDATE_URL'])) {
            $settings->updates = clone ($settings->updates ?? new \stdClass());
            $settings->updates->source = $values['ASTERISM_UPDATE_URL'];
        }
        $defaults = $values + Settings::GROUPS['identity'] + Settings::GROUPS['ask'];
        $type = $defaults['ASTERISM_LOGIN'];
        if ('local' === $type) {
            unset($settings->oauth);
        } elseif ('profile' !== $type) {
            $settings->oauth = (object) ['provider' => self::provider($defaults)];
        }
        if (isset($settings->oauth) && isset($values['ASTERISM_REDIRECT_HOSTS'])) {
            $settings->oauth = clone $settings->oauth;
            $settings->oauth->redirect_hosts = self::hosts($values['ASTERISM_REDIRECT_HOSTS']);
        }
        if (array_intersect_key($values, Settings::GROUPS['ask'])) {
            $settings->assistant = self::assistant($settings->assistant ?? new \stdClass(), $values);
        }

        return YamlDocument::validate((object) ['settings' => $settings])->settings;
    }

    /** @return array<string,string> Reflect installed defaults in the form without resolving a secret. */
    public static function profile(\stdClass $settings): array
    {
        return [
            'DEFAULT_URI' => $settings->public_url ?? '',
            'ASTERISM_REDIRECT_HOSTS' => implode(', ', $settings->oauth->redirect_hosts ?? []),
            'ASTERISM_POLICY' => $settings->policy ?? 'deny',
            'ASTERISM_UPDATE_URL' => $settings->updates->source ?? '',
            'ASTERISM_ASK_ENABLED' => ($settings->assistant->enabled ?? false) ? '1' : '0',
            'ASTERISM_ASK_URL' => $settings->assistant->endpoint ?? '',
            'ASTERISM_ASK_MODEL' => $settings->assistant->model ?? '',
            'ASTERISM_ASK_API_KEY' => $settings->assistant->api_key ?? '',
        ];
    }

    /** @param array<string,string> $values Apply only explicitly configured fields. */
    private static function assistant(\stdClass $original, #[\SensitiveParameter] array $values): \stdClass
    {
        $assistant = clone $original;
        if (isset($values['ASTERISM_ASK_ENABLED'])) {
            $assistant->enabled = '1' === $values['ASTERISM_ASK_ENABLED'];
        }
        foreach (['ASTERISM_ASK_URL' => 'endpoint', 'ASTERISM_ASK_MODEL' => 'model'] as $key => $property) {
            if (isset($values[$key])) {
                unset($assistant->$property);
                if ('' !== $values[$key]) {
                    $assistant->$property = $values[$key];
                }
            }
        }
        if (isset($values['ASTERISM_ASK_API_KEY'])) {
            unset($assistant->api_key);
            if ('' !== $values['ASTERISM_ASK_API_KEY']) {
                $assistant->api_key = '%env(ASTERISM_ASK_API_KEY)%';
            }
        }

        return $assistant;
    }

    /** @return list<string> */
    public static function hosts(string $csv): array
    {
        $hosts = '' === trim($csv) ? [] : array_map('trim', explode(',', strtolower($csv)));
        foreach ($hosts as $host) {
            if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                throw new InvalidConfiguration('Invalid redirect host.');
            }
        }

        return $hosts;
    }

    /** @return list<string> Only request an additional group scope for providers that require one. */
    private static function scopes(string $groups): array
    {
        $scopes = ['openid', 'email', 'profile'];
        if ('' !== $groups && !in_array($groups, $scopes, true)) {
            $scopes[] = $groups;
        }

        return $scopes;
    }

    /** @param array<string,string> $values */
    private static function provider(#[\SensitiveParameter] array $values): \stdClass
    {
        return match ($values['ASTERISM_LOGIN']) {
            'oidc' => (object) [
                'type' => 'oidc', 'issuer' => $values['OIDC_ISSUER'], 'client_id' => $values['OIDC_CLIENT_ID'],
                'client_secret' => '%env(OIDC_CLIENT_SECRET)%', 'groups' => $values['OIDC_GROUPS_CLAIM'],
                'scopes' => self::scopes($values['OIDC_GROUPS_SCOPE']),
            ],
            'ldap' => (object) [
                'type' => 'ldap', 'issuer' => $values['LDAP_HOST'], 'host' => $values['LDAP_HOST'],
                'base_dn' => $values['LDAP_BASE_DN'], 'bind_dn' => $values['LDAP_BIND_DN'],
                'port' => (int) $values['LDAP_PORT'], 'bind_password' => '%env(LDAP_BIND_PASSWORD)%',
                'username' => $values['LDAP_USERNAME'], 'subject' => $values['LDAP_SUBJECT'],
                'groups' => $values['LDAP_GROUPS'],
            ],
            default => throw new InvalidConfiguration('Invalid login provider.'),
        };
    }
}
