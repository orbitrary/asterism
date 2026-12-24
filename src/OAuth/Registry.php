<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Storage\Vault;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/** Present one registered client and the gateway scope to the grants for a single request. */
final readonly class Registry implements ClientRepositoryInterface, ScopeRepositoryInterface
{
    private function __construct(private Client $client)
    {
    }

    /**
     * Require the same resource on authorization, code exchange and refresh.
     *
     * @param array<string, mixed> $params
     */
    public static function forRequest(Vault $vault, #[\SensitiveParameter] array $params, string $resource): self
    {
        foreach ($params as $value) {
            if (!is_string($value) || trim($value) !== $value || strlen($value) > 16384) {
                throw new OAuthFailure('invalid_request');
            }
        }
        if (($params['resource'] ?? null) !== $resource || '' === $resource) {
            throw new OAuthFailure('invalid_target');
        }
        if (($params['scope'] ?? Scope::Mcp->value) !== Scope::Mcp->value) {
            throw new OAuthFailure('invalid_scope');
        }
        $id = $params['client_id'] ?? '';
        if ('' === $id || strlen($id) > 512 || isset($params['client_secret']) || isset($params['client_assertion'])) {
            throw new OAuthFailure('invalid_client');
        }
        $registration = $vault->get('clients', $id);
        if (($registration['resource'] ?? null) !== $resource) {
            throw new OAuthFailure('invalid_client');
        }

        return new self(new Client($id, $registration['client_name'], $registration['redirect_uris']));
    }

    /** Also require the registered port for loopback callbacks, where League normally allows any port. */
    public function requireCallback(?string $redirect): void
    {
        if (null === $redirect || !in_array($redirect, $this->client->getRedirectUri(), true)) {
            throw new OAuthFailure('invalid_request');
        }
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        return $this->client->getIdentifier() === $clientIdentifier ? $this->client : null;
    }

    /** This registry never authenticates confidential clients. */
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return false;
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return Scope::tryFrom($identifier);
    }

    /** Both grants must carry exactly one validated scope. */
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null,
    ): array {
        if ([Scope::Mcp] !== array_values($scopes)) {
            throw new OAuthFailure('invalid_scope');
        }

        return $scopes;
    }
}
