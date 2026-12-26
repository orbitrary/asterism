<?php

declare(strict_types=1);

namespace App\Access;

use App\Account\Account;
use App\Account\Accounts;
use App\Configuration\GatewayConfig;
use App\Identity\IdentityFailure;
use App\Identity\Providers;
use App\OAuth\Server;
use App\Storage\StorageFailure;
use App\Storage\Vault;
use App\Storage\VaultCipher;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/** Only an immutable subject and its provider authorization survive the short profile cache. */
final readonly class Sessions
{
    public const COOKIE = '__Host-asterism-owner';

    public function __construct(
        private Vault $vault,
        private Providers $providers,
        private Server $server,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private ?Accounts $accounts = null,
    ) {
    }

    /** Local keys are independent of OAuth. Opaque access tokens must match this resource. */
    public function authenticate(Request $request, GatewayConfig $config): ?Principal
    {
        $header = $request->headers->get('Authorization', '');
        $local = $config->authenticate($header);
        if (
            $local || !$config->security->enabled() || $request->getSchemeAndHttpHost() !== $config->security->origin
            || !preg_match('/\ABearer (\S{32,4096})\z/i', $header, $match)
        ) {
            return $local;
        }
        $session = $this->server->session($match[1], $config->security->resource());

        return null === $session ? null : $this->resolve($session, $config);
    }

    /** This cookie can confirm ownership on the credential form. It cannot authorize API calls. */
    public function browser(Request $request, GatewayConfig $config): ?Principal
    {
        $id = $request->cookies->get(self::COOKIE, '');
        if (!$config->security->enabled() || !preg_match('/\A[a-f0-9]{64}\z/', $id)) {
            return null;
        }

        return $this->resolve($id, $config);
    }

    /** End the login at provider expiry even if the gateway refresh token lives longer. */
    public function open(
        #[\SensitiveParameter] Principal $principal,
        GatewayConfig $config,
        ?Account $account = null,
    ): string {
        $id = bin2hex(random_bytes(32));
        $end = min($this->clock->now()->getTimestamp() + 28800, $principal->expiresAt ?? PHP_INT_MAX);
        $this->vault->put('login', $id, [
            'version' => $config->security->version(), 'id' => $principal->id, 'issuer' => $principal->issuer,
            'subject_token' => $principal->subjectToken, 'expires' => $end,
            'account' => $account?->id, 'revision' => $account?->revision,
        ], $end);
        if ('account' !== $principal->issuer) {
            $this->profile($id, $config, $principal);
        }

        return $id;
    }

    /** Refresh external proof and service credentials without replacing stored account memberships. */
    public function resolve(#[\SensitiveParameter] string $sessionId, GatewayConfig $config): ?Principal
    {
        $record = $this->vault->get('login', $sessionId);
        if (!$record || !$config->security->enabled() || $record['version'] !== $config->security->version()) {
            return null;
        }
        $user = null;
        if (isset($record['account'])) {
            $user = $this->accounts?->find('id', $record['account']);
            if (!$user?->active() || $user->revision !== $record['revision']) {
                return null;
            }
            if ('account' === $record['issuer']) {
                return $user->principal();
            }
        }
        if (!$config->security->provider) {
            return null;
        }
        $identity = new Principal(
            $record['id'],
            '',
            [],
            $record['issuer'],
            [],
            $record['subject_token'],
            $record['expires'],
        );
        try {
            $fresh = $this->profile($sessionId, $config, $identity);
            if (!$user) {
                return $fresh;
            }

            return $fresh->key() === $user->external && strtolower($fresh->email ?? '') === $user->email
                ? $user->principal($fresh) : null;
        } catch (IdentityFailure) {
            $this->vault->delete('login', $sessionId);

            return null;
        }
    }

    /** Encrypt disposable profile data separately from the durable grant store. */
    private function profile(string $id, GatewayConfig $config, #[\SensitiveParameter] Principal $principal): Principal
    {
        $key = $this->vault->derive('profile-cache');
        $cipher = new VaultCipher(base64_encode($key));
        $name = 'asterism.profile.' . hash('sha256', $key . $id);
        $item = $this->cache->getItem($name);
        $now = $this->clock->now()->getTimestamp();
        if ('' === $principal->username) {
            $cached = $this->cachedProfile($principal, $cipher, $item, $now);
            if (null !== $cached) {
                return $cached;
            }
            $principal = $this->providers->renew($config->security->provider, $principal);
        }
        $ttl = $config->security->ttl;
        $data = [
            'username' => $principal->username, 'groups' => $principal->groups, 'claims' => $principal->claims,
            'email' => $principal->email, 'verified' => $principal->verified,
        ];
        $this->cache->save($item->set($cipher->seal($name, $data, $now + $ttl))->expiresAfter($ttl));

        return $principal;
    }

    /** Only the disposable profile may be rebuilt. A missing or unreadable copy requires fresh provider data. */
    private function cachedProfile(
        #[\SensitiveParameter] Principal $identity,
        VaultCipher $cipher,
        CacheItemInterface $item,
        int $now,
    ): ?Principal {
        if (!$item->isHit() || !is_string($record = $item->get())) {
            return null;
        }
        try {
            [$data, $expires] = $cipher->open($item->getKey(), $record);
        } catch (StorageFailure) {
            return null;
        }
        if (null === $expires || $expires <= $now) {
            return null;
        }

        return new Principal(
            $identity->id,
            $data['username'],
            $data['groups'],
            $identity->issuer,
            $data['claims'],
            $identity->subjectToken,
            $identity->expiresAt,
            $data['email'] ?? null,
            $data['verified'] ?? false,
        );
    }
}
