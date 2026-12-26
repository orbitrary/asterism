<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Storage\Vault;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;

/** One allowlist and one precedence rule for forms, JSON, CLI and runtime. */
final readonly class Settings
{
    public const GROUPS = [
        'general' => [
            'DEFAULT_URI' => '', 'ASTERISM_REGISTRATION' => '0', 'ASTERISM_REDIRECT_HOSTS' => '',
            'ASTERISM_POLICY' => 'deny', 'ASTERISM_UPDATE_URL' => '',
        ],
        'mail' => ['MAILER_DSN' => '', 'MAILER_FROM' => ''],
        'identity' => [
            'ASTERISM_LOGIN' => 'profile', 'OIDC_ISSUER' => '', 'OIDC_CLIENT_ID' => '', 'OIDC_CLIENT_SECRET' => '',
            'OIDC_GROUPS_CLAIM' => 'groups', 'OIDC_GROUPS_SCOPE' => '',
            'LDAP_HOST' => '', 'LDAP_PORT' => '636', 'LDAP_BASE_DN' => '', 'LDAP_BIND_DN' => '',
            'LDAP_BIND_PASSWORD' => '', 'LDAP_USERNAME' => 'uid', 'LDAP_SUBJECT' => 'entryUUID',
            'LDAP_MAIL' => 'mail', 'LDAP_VERIFIED' => '', 'LDAP_GROUPS' => 'memberOf',
        ],
        'ask' => [
            'ASTERISM_ASK_ENABLED' => '0', 'ASTERISM_ASK_URL' => '', 'ASTERISM_ASK_MODEL' => '',
            'ASTERISM_ASK_API_KEY' => '', 'ASTERISM_ASK_DEBUG' => '0',
        ],
        'sync' => [
            'ASTERISM_EXPORT_DIR' => '', 'ASTERISM_EXPORT_FORMAT' => 'yaml',
            'ASTERISM_AUTO_EXPORT' => '0', 'ASTERISM_WATCH_SECONDS' => '0',
        ],
    ];
    private const PRIVATE = ['MAILER_DSN', 'OIDC_CLIENT_SECRET', 'LDAP_BIND_PASSWORD', 'ASTERISM_ASK_API_KEY'];
    private const FLAGS = [
        'ASTERISM_REGISTRATION', 'ASTERISM_ASK_ENABLED', 'ASTERISM_ASK_DEBUG', 'ASTERISM_AUTO_EXPORT',
    ];
    private const CHOICES = [
        'ASTERISM_LOGIN' => ['profile', 'local', 'oidc', 'ldap'],
        'ASTERISM_POLICY' => ['deny', 'hold', 'permit', 'confirm', 'hidden'],
        'ASTERISM_EXPORT_FORMAT' => ['yaml', 'json'],
    ];

    public function __construct(
        private Vault $vault,
        private ?YamlFiles $profile = null,
        #[Autowire('%env(ASTERISM_CONFIG)%')] private string $file = 'asterism.yaml',
    ) {
    }

    /** @return array<string,string> Explicit settings only, including empty environment overrides. */
    public function configured(): array
    {
        $values = $this->vault->get('administration', 'settings') ?? [];
        foreach (array_merge(...array_values(self::GROUPS)) as $key => $_) {
            if (null !== $value = self::environment($key)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /** @return array<string,string> */
    public function values(): array
    {
        return $this->configured() + array_merge(...array_values(self::GROUPS));
    }

    /** Read only recognized names, never HTTP request headers. */
    private static function environment(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if (
            'DEFAULT_URI' === $key && ($_SERVER['SYMFONY_PROJECT_DEFAULT_ROUTE_URL'] ?? '') === $value . '/'
            && preg_match('~^http://127\.0\.0\.1:\d+$~', (string) $value)
        ) {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    /** @return array<string,array<string,mixed>> Secret values can be replaced or cleared, never retrieved. */
    public function fields(): array
    {
        $config = $this->profile?->read($this->file)->settings ?? new \stdClass();
        $values = $this->configured() + RuntimeSettings::profile($config) + array_merge(...array_values(self::GROUPS));
        $fields = [];
        foreach (self::GROUPS as $group => $items) {
            foreach ($items as $name => $default) {
                $private = in_array($name, self::PRIVATE, true);
                $fields[$name] = [
                    'group' => $group, 'value' => $private ? '' : $values[$name],
                    'locked' => null !== self::environment($name), 'private' => $private,
                    'set' => '' !== $values[$name], 'choices' => self::CHOICES[$name] ?? [],
                    'flag' => in_array($name, self::FLAGS, true),
                ];
            }
        }

        return $fields;
    }

    /** @param array<string,mixed> $patch Null removes a stored override. Caller validates the compiled result. */
    public function save(#[\SensitiveParameter] array $patch): void
    {
        $fields = $this->fields();
        $saved = $this->vault->get('administration', 'settings') ?? [];
        foreach ($patch as $name => $value) {
            if (!isset($fields[$name]) || $fields[$name]['locked']) {
                throw new \DomainException('locked_setting');
            }
            if (null === $value) {
                unset($saved[$name]);
                continue;
            }
            if (is_bool($value) && $fields[$name]['flag']) {
                $value = $value ? '1' : '0';
            }
            if (is_int($value) && in_array($name, ['LDAP_PORT', 'ASTERISM_WATCH_SECONDS'], true)) {
                $value = (string) $value;
            }
            if (!is_string($value) || strlen($value) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new \DomainException('invalid_setting');
            }
            $saved[$name] = $fields[$name]['private'] ? $value : trim($value);
        }
        $this->vault->put('administration', 'settings', $saved);
        self::validate($this->values());
    }

    /** @param array<string,string> $values Validate dependent fields as a single unit. */
    private static function validate(#[\SensitiveParameter] array $values): void
    {
        foreach (self::CHOICES as $name => $choices) {
            if (!in_array($values[$name], $choices, true)) {
                throw new \DomainException('invalid_setting');
            }
        }
        foreach (self::FLAGS as $name) {
            if (!in_array($values[$name], ['0', '1'], true)) {
                throw new \DomainException('invalid_setting');
            }
        }
        // A group scope is one OAuth scope-token (RFC 6749 section 3.3).
        if (
            ($values['MAILER_FROM'] && !filter_var($values['MAILER_FROM'], FILTER_VALIDATE_EMAIL))
            || !preg_match('/\A[a-zA-Z0-9_.:\/-]{1,128}\z/', $values['OIDC_GROUPS_CLAIM'])
            || !preg_match('/\A[\x21\x23-\x5b\x5d-\x7e]{0,512}\z/', $values['OIDC_GROUPS_SCOPE'])
            || '' === $values['LDAP_GROUPS']
            || !ctype_digit($values['LDAP_PORT'])
            || (int) $values['LDAP_PORT'] < 1 || (int) $values['LDAP_PORT'] > 65535
            || !ctype_digit($values['ASTERISM_WATCH_SECONDS']) || (int) $values['ASTERISM_WATCH_SECONDS'] > 86400
            || ($values['ASTERISM_UPDATE_URL'] && !UpdateSettings::validUrl($values['ASTERISM_UPDATE_URL']))
        ) {
            throw new \DomainException('invalid_setting');
        }
        foreach (['LDAP_USERNAME', 'LDAP_SUBJECT', 'LDAP_MAIL', 'LDAP_VERIFIED', 'LDAP_GROUPS'] as $name) {
            if ('' !== $values[$name] && !preg_match('/\A[a-zA-Z][a-zA-Z0-9-]*\z/', $values[$name])) {
                throw new \DomainException('invalid_setting');
            }
        }
        if ('' !== $values['MAILER_DSN']) {
            self::transport($values['MAILER_DSN']);
        }
    }

    /** Only SMTP transports can be configured through the service. */
    public static function transport(#[\SensitiveParameter] string $dsn): TransportInterface
    {
        try {
            if (preg_match('~^smtps?://[^\s]+$~D', $dsn)) {
                return Transport::fromDsn($dsn);
            }
        } catch (\Throwable) {
            // DSN parsing failures may contain credentials.
        }
        throw new \DomainException('invalid_mailer');
    }
}
