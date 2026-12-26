<?php

declare(strict_types=1);

namespace App\Identity;

use App\Access\Principal;

/**
 * Project a provider response onto the minimum fields needed for access and credentials.
 *
 * @phpstan-import-type Provider from \App\Configuration\SecuritySettings
 */
final class Profile
{
    /**
     * Partition identity ownership even if multiple sources return the same subject.
     *
     * @param array{type?: string, issuer?: string} $config
     */
    public static function issuer(#[\SensitiveParameter] array $config): string
    {
        return match ($config['type'] ?? null) {
            'oidc' => $config['issuer'],
            'oauth' => 'oauth:' . $config['issuer'],
            'ldap' => 'ldap:' . $config['issuer'],
            default => throw new IdentityFailure(),
        };
    }

    /**
     * Keep only explicitly selected credential fields and reject malformed access data.
     *
     * @param Provider $config
     * @param array<string, mixed> $fields
     */
    public static function principal(
        #[\SensitiveParameter] array $config,
        #[\SensitiveParameter] array $fields,
        #[\SensitiveParameter] ?string $token = null,
        ?int $expires = null,
    ): Principal {
        $name = 'oidc' === $config['type'] ? 'sub' : ($config['subject'] ?? 'sub');
        $subject = $fields[$name] ?? null;
        if ('oauth' === $config['type'] && is_int($subject)) {
            $subject = (string) $subject;
        }
        $id = self::text($subject);
        $username = self::text($fields[$config['username'] ?? 'preferred_username'] ?? $id);
        $groups = $fields[$config['groups'] ?? 'groups'] ?? [];
        if (!is_array($groups) || !array_is_list($groups) || count($groups) > 1024) {
            throw new IdentityFailure();
        }
        $claims = [];
        foreach ($config['credentials'] ?? [] as $name) {
            if (isset($fields[$name])) {
                $claims[$name] = self::text($fields[$name], 16384);
            }
        }

        return new Principal(
            $id,
            $username,
            array_map(self::text(...), $groups),
            self::issuer($config),
            $claims,
            $token,
            $expires,
            is_string($email = $fields[$config['mail'] ?? 'email'] ?? null) ? $email : null,
            'ldap' === $config['type']
                ? ('' !== ($config['verified'] ?? '') && in_array(
                    $fields[$config['verified']] ?? null,
                    ['TRUE', 'true', '1'],
                    true
                ))
                : true === ($fields['email_verified'] ?? false),
        );
    }

    /** Reject empty, oversized and non-textual identifiers, group names and credentials. */
    private static function text(#[\SensitiveParameter] mixed $value, int $max = 1024): string
    {
        if (
            !is_string($value)
            || '' === trim($value)
            || strlen($value) > $max
            || 0 !== preg_match('/\p{Cc}/u', $value)
        ) {
            throw new IdentityFailure();
        }

        return $value;
    }
}
