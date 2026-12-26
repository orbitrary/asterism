<?php

declare(strict_types=1);

namespace App\Credentials;

use App\Configuration\InvalidConfiguration;
use App\Configuration\SecuritySettings;
use App\Gateway\ToolFailure;

/** The ordered list is operator controlled. A missing provider never selects an implicit service account. */
final readonly class CredentialPlan
{
    /** @param list<\stdClass> $providers */
    public function __construct(public string $type, public array $providers, public ?string $header = null)
    {
    }

    /** Reject unusable or ambiguous credential policies before accepting traffic. */
    public static function fromConfig(\stdClass $node, SecuritySettings $security, bool $vault): self
    {
        $auth = $node->auth;
        $sources = $auth->providers ?? [(object) ['type' => 'service']];
        $types = array_column($sources, 'type');
        // Remote discovery can use a service credential excluded from the execution provider list.
        $service = in_array('service', $types, true);
        $remote = in_array($node->type, ['mcp', 'openapi'], true);
        if (
            count($types) !== count(array_unique($types))
            || ($service && !isset($auth->credentials))
            || (!$service && !$remote && isset($auth->credentials))
            || (in_array('personal', $types, true) && (!$security->origin || !$vault))
            || (in_array('exchange', $types, true) && (!$security->exchange || 'ldap' === $security->provider['type']))
        ) {
            throw new InvalidConfiguration("Invalid credential providers or vault for $node->id.");
        }
        foreach ($sources as $source) {
            if (
                'claim' === $source->type
                && !in_array($source->claim, $security->provider['credentials'] ?? [], true)
            ) {
                throw new InvalidConfiguration("Credential claim is not allowlisted for $node->id.");
            }
        }
        if (
            ('custom' === $auth->type) !== isset($auth->header)
            || (isset($auth->header) && !preg_match(
                '/\AX-(?!Forwarded|Original|Rewrite|HTTP|Method|Real-IP)[A-Za-z0-9-]+\z/i',
                $auth->header
            ))
        ) {
            throw new InvalidConfiguration("Invalid custom credential header for $node->id.");
        }

        return new self($auth->type, $sources, $auth->header ?? null);
    }

    /** Personal credentials must be enabled for this particular destination. */
    public function personal(): bool
    {
        return in_array('personal', array_column($this->providers, 'type'), true);
    }

    /** @return array<string,string> The only headers that may be derived from a credential. */
    public function headers(#[\SensitiveParameter] string $value): array
    {
        if (
            '' === trim($value) || strlen($value) > 16384 || 0 !== preg_match('/\p{Cc}/u', $value)
            || (in_array($this->type, ['bearer', 'token'], true) && !preg_match('#\A[A-Za-z0-9._~+/-]+=*\z#', $value))
        ) {
            throw new ToolFailure('invalid_upstream_credential');
        }

        return match ($this->type) {
            'bearer' => ['Authorization' => 'Bearer ' . $value],
            'token' => ['Authorization' => 'Token ' . $value],
            'basic' => ['Authorization' => 'Basic ' . base64_encode($this->login($value))],
            'custom' => [$this->header => $value],
            default => throw new ToolFailure('invalid_upstream_credential'),
        };
    }

    /**
     * Compare JSON string contents with the same escaping used for catalog entries and tool results.
     *
     * @param list<string> $secrets
     */
    public static function echoed(string $json, #[\SensitiveParameter] array $secrets): bool
    {
        foreach ($secrets as $secret) {
            $quoted = json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (false !== $quoted && str_contains($json, substr($quoted, 1, -1))) {
                return true;
            }
        }

        return false;
    }

    /** Basic credentials use separately URI-encoded username and password. */
    public function login(#[\SensitiveParameter] string $value): string
    {
        [$name, $password] = array_map('rawurldecode', array_pad(explode(':', $value, 2), 2, ''));
        if (
            '' === $name
            || '' === $password
            || str_contains($name, ':')
            || preg_match('/[\x00-\x1f\x7f]/', $name . $password)
        ) {
            throw new ToolFailure('invalid_upstream_credential');
        }

        return $name . ':' . $password;
    }
}
