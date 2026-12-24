<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Configuration\SecuritySettings;
use App\Storage\Vault;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/** Dynamic registrations are public clients with no shared secret, fixed grants and exact callbacks. */
final readonly class Registration
{
    public const GRANTS = ['authorization_code', 'refresh_token'];
    private const LIFETIME = 30 * 86400;
    private const RESERVED = [
        'code', 'state', 'iss', 'error', 'error_description', 'error_uri', 'access_token', 'refresh_token', 'id_token',
    ];

    public function __construct(private Vault $vault, private ClockInterface $clock)
    {
    }

    /**
     * Retain only the metadata needed to display consent and bind future exchanges.
     *
     * @return array{
     *     client_name: string, redirect_uris: list<string>, client_id: string, client_id_issued_at: int,
     *     token_endpoint_auth_method: 'none', grant_types: list<string>, response_types: list<string>, scope: string
     * }
     */
    public function create(Request $request, SecuritySettings $settings): array
    {
        $body = Parameters::body($request, 'application/json');
        try {
            $input = json_decode($body, depth: 8, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new OAuthFailure('invalid_client_metadata');
        }
        if (!$input instanceof \stdClass) {
            throw new OAuthFailure('invalid_client_metadata');
        }
        $input = (object) ((array) $input + [
            'client_name' => 'MCP client',
            'grant_types' => self::GRANTS,
            'response_types' => ['code'],
            'scope' => Scope::Mcp->value,
        ]);
        $this->validate($input, $settings->redirectHosts);
        $id = bin2hex(random_bytes(32));
        $now = $this->clock->now()->getTimestamp();
        $record = ['client_name' => $input->client_name, 'redirect_uris' => $input->redirect_uris];
        $this->vault->put('clients', $id, $record + ['resource' => $settings->resource()], $now + self::LIFETIME);

        return $record + [
            'client_id' => $id,
            'client_id_issued_at' => $now,
            'token_endpoint_auth_method' => 'none',
            'grant_types' => self::GRANTS,
            'response_types' => ['code'],
            'scope' => Scope::Mcp->value,
        ];
    }

    /** Renew a registration only after successful validation of the user's session. */
    public function renew(string $id): void
    {
        $this->vault->locked('oauth', function () use ($id): void {
            $client = $this->vault->get('clients', $id) ?? throw new OAuthFailure('invalid_client');
            $this->vault->put('clients', $id, $client, $this->clock->now()->getTimestamp() + self::LIFETIME);
        });
    }

    /**
     * Ignore optional URLs and other metadata. Never fetch client-supplied documents.
     *
     * @param list<string> $hosts
     */
    private function validate(\stdClass $input, array $hosts): void
    {
        $name = $input->client_name;
        $grants = $input->grant_types;
        if (
            'none' !== ($input->token_endpoint_auth_method ?? null) || property_exists($input, 'client_secret')
            || ['code'] !== $input->response_types || Scope::Mcp->value !== $input->scope
            || !is_string($name) || '' === trim($name) || strlen($name) > 128
            || preg_match('/[\p{Cc}\p{Cf}<>]/u', $name)
            || !in_array($grants, [self::GRANTS, array_reverse(self::GRANTS), ['authorization_code']], true)
        ) {
            throw new OAuthFailure('invalid_client_metadata');
        }
        $redirects = $input->redirect_uris ?? null;
        if (!is_array($redirects) || !$redirects || count($redirects) > 8) {
            throw new OAuthFailure('invalid_redirect_uri');
        }
        foreach ($redirects as $uri) {
            self::requireRedirect($uri, $hosts);
        }
        if ($redirects !== array_unique($redirects)) {
            throw new OAuthFailure('invalid_redirect_uri');
        }
    }

    /**
     * Require HTTPS outside literal loopback. Preserve the exact callback, including port and query.
     *
     * @param list<string> $allowedHosts
     */
    public static function requireRedirect(mixed $uri, array $allowedHosts): void
    {
        if (
            !is_string($uri) || strlen($uri) > 2048 || !filter_var($uri, FILTER_VALIDATE_URL) || strpbrk($uri, "\\#")
            || preg_match('/%(?![0-9a-f]{2})|%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)/i', $uri)
        ) {
            throw new OAuthFailure('invalid_redirect_uri');
        }
        $parts = parse_url($uri);
        $host = strtolower($parts['host'] ?? '');
        $loopback = 'http' === $parts['scheme'] && in_array($host, ['127.0.0.1', '[::1]'], true);
        if (
            '' === $host || isset($parts['user']) || isset($parts['pass']) || 0 === ($parts['port'] ?? null)
            || (!$loopback && 'https' !== $parts['scheme'])
            || ($allowedHosts && !in_array($host, $allowedHosts, true))
        ) {
            throw new OAuthFailure('invalid_redirect_uri');
        }
        try {
            $query = $parts['query'] ?? '';
            $keys = array_keys(Parameters::pairs($query));
        } catch (OAuthFailure) {
            throw new OAuthFailure('invalid_redirect_uri');
        }
        if (str_contains($query, ';') || array_intersect(self::RESERVED, array_map('strtolower', $keys))) {
            throw new OAuthFailure('invalid_redirect_uri');
        }
    }
}
