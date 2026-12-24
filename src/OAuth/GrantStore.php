<?php

declare(strict_types=1);

namespace App\OAuth;

use App\Storage\Vault;
use Defuse\Crypto\Key;

/**
 * One encrypted record per authorization. Token digests locate it without storing bearer values.
 *
 * @phpstan-import-type TokenResponse from Server
 * @phpstan-import-type TokenState from Tokens
 * @phpstan-type Grant array{
 *     client: string, resource: string, scope: string, session: string,
 *     key: string, tokens: TokenState, refresh?: string
 * }
 */
final readonly class GrantStore
{
    public function __construct(private Vault $vault)
    {
    }

    /**
     * The encrypted code's digest identifies the grant through all subsequent refreshes.
     *
     * @param array<string, string> $query
     */
    public function authorize(
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] array $query,
        #[\SensitiveParameter] string $session,
        #[\SensitiveParameter] Key $key,
        Tokens $tokens,
    ): void {
        $state = $tokens->snapshot();
        $this->vault->put('oauth_grants', hash('sha256', $code), [
            'client' => $query['client_id'],
            'resource' => $query['resource'],
            'scope' => Scope::Mcp->value,
            'session' => $session,
            'key' => $key->saveToAsciiSafeString(),
            'tokens' => $state,
        ], $state['expires']);
    }

    /**
     * Keep validation, issuance and rotation in one local critical section.
     *
     * @param array<string, string> $form
     * @param \Closure(Tokens, Key): TokenResponse $issue Invokes League without network requests.
     * @return TokenResponse
     */
    public function exchange(#[\SensitiveParameter] array $form, \Closure $issue): array
    {
        return $this->vault->locked('oauth', function () use ($form, $issue): array {
            [$id, $grant] = $this->lookup($form);
            $tokens = new Tokens($grant['tokens']);
            $response = $issue($tokens, Key::loadFromAsciiSafeString($grant['key']));
            $state = $tokens->snapshot();
            $grant['tokens'] = $state;
            $grant['refresh'] = hash('sha256', $response['refresh_token']);

            // Pointers alone cannot authorize anything. Publish the active pair last.
            $this->vault->put('oauth_access', $state['access'], ['id' => $id], $state['access_expires']);
            $this->vault->put('oauth_refresh', $grant['refresh'], ['id' => $id], $state['expires']);
            $this->vault->put('oauth_grants', $id, $grant, $state['expires']);

            return $response;
        });
    }

    /**
     * A replay by the same client revokes the active descendants, including any newer refresh token.
     *
     * @param array<string, string> $form
     * @return array{string, Grant}
     */
    private function lookup(#[\SensitiveParameter] array $form): array
    {
        $refresh = 'refresh_token' === $form['grant_type'];
        $credential = $form[$refresh ? 'refresh_token' : 'code'] ?? '';
        if ('' === $credential) {
            throw new OAuthFailure('invalid_request');
        }
        $digest = hash('sha256', $credential);
        $id = $refresh ? ($this->vault->get('oauth_refresh', $digest)['id'] ?? null) : $digest;
        $grant = null === $id ? null : $this->vault->get('oauth_grants', $id);
        if (!$grant || $grant['client'] !== $form['client_id'] || $grant['resource'] !== $form['resource']) {
            throw new OAuthFailure('invalid_grant');
        }
        if ($refresh ? ($grant['refresh'] ?? null) !== $digest : !isset($grant['tokens']['code'])) {
            $this->invalidate($id, $grant['session']);
            throw new OAuthFailure('invalid_grant');
        }

        return [$id, $grant];
    }

    /** Each grant owns one login. A revoked grant also ends browser proof and releases the provider token. */
    private function invalidate(string $id, #[\SensitiveParameter] string $session): void
    {
        $this->vault->delete('oauth_grants', $id);
        $this->vault->delete('login', $session);
    }

    /** A removed registration, expired pointer or rotated access token cannot resolve a session. */
    public function session(#[\SensitiveParameter] string $token, string $resource): ?string
    {
        $digest = hash('sha256', $token);
        $pointer = $this->vault->get('oauth_access', $digest);
        $grant = $pointer ? $this->vault->get('oauth_grants', $pointer['id']) : null;
        if (
            !$grant || $grant['resource'] !== $resource || $grant['scope'] !== Scope::Mcp->value
            || ($grant['tokens']['access'] ?? null) !== $digest || $grant['tokens']['access_expires'] <= time()
        ) {
            return null;
        }
        $client = $this->vault->get('clients', $grant['client']);

        return ($client['resource'] ?? null) === $resource ? $grant['session'] : null;
    }

    /** Revoke the pair using either active token. Unknown tokens and client mismatches are silent. */
    public function revoke(#[\SensitiveParameter] string $token, string $clientId): void
    {
        $digest = hash('sha256', $token);
        $this->vault->locked('oauth', function () use ($digest, $clientId): void {
            $pointer = $this->vault->get('oauth_access', $digest) ?? $this->vault->get('oauth_refresh', $digest);
            $grant = $pointer ? $this->vault->get('oauth_grants', $pointer['id']) : null;
            if (
                $grant && $grant['client'] === $clientId
                && ($digest === ($grant['tokens']['access'] ?? null) || $digest === ($grant['refresh'] ?? null))
            ) {
                $this->invalidate($pointer['id'], $grant['session']);
            }
        });
    }
}
