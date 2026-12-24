<?php

declare(strict_types=1);

namespace App\OAuth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

/**
 * Stage League's repository updates for one grant. GrantStore publishes the full
 * snapshot in one write after League has validated the request and built its response.
 *
 * @phpstan-type TokenState array{
 *     code?: string, access?: string, refresh?: string, expires?: int, access_expires?: int
 * }
 */
final class Tokens implements
    AuthCodeRepositoryInterface,
    AccessTokenRepositoryInterface,
    RefreshTokenRepositoryInterface
{
    /** @param TokenState $state */
    public function __construct(private array $state = [])
    {
    }

    /**
     * Return the staged identifiers, access verifier and expiration times.
     *
     * @return TokenState
     */
    public function snapshot(): array
    {
        return $this->state;
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthorizationCode();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->state['code'] = $authCodeEntity->getIdentifier();
        $this->state['expires'] = $authCodeEntity->getExpiryDateTime()->getTimestamp();
    }

    public function isAuthCodeRevoked(string $codeId): bool
    {
        return ($this->state['code'] ?? null) !== $codeId;
    }

    public function revokeAuthCode(string $codeId): void
    {
        if (!$this->isAuthCodeRevoked($codeId)) {
            unset($this->state['code']);
        }
    }

    public function getNewToken(
        ClientEntityInterface $clientEntity,
        array $scopes,
        ?string $userIdentifier = null,
    ): AccessTokenEntityInterface {
        $token = new AccessToken();
        $token->setClient($clientEntity);
        $token->setUserIdentifier($userIdentifier ?? throw new OAuthFailure('invalid_grant'));
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }

        return $token;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->state['access'] = hash('sha256', $accessTokenEntity->getIdentifier());
        $this->state['access_expires'] = $accessTokenEntity->getExpiryDateTime()->getTimestamp();
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return ($this->state['access'] ?? null) !== hash('sha256', $tokenId);
    }

    public function revokeAccessToken(string $tokenId): void
    {
        if (!$this->isAccessTokenRevoked($tokenId)) {
            unset($this->state['access'], $this->state['access_expires']);
        }
    }

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshToken();
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->state['refresh'] = $refreshTokenEntity->getIdentifier();
        $this->state['expires'] = $refreshTokenEntity->getExpiryDateTime()->getTimestamp();
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return ($this->state['refresh'] ?? null) !== $tokenId;
    }

    public function revokeRefreshToken(string $tokenId): void
    {
        if (!$this->isRefreshTokenRevoked($tokenId)) {
            unset($this->state['refresh']);
        }
    }
}
