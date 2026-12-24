<?php

declare(strict_types=1);

namespace App\Confirmation;

use App\Gateway\ToolFailure;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Remember proof of a separate password check in the browser, independent of API authentication.
 *
 * @phpstan-type Identity array{id: string, revision: string}
 */
final readonly class ConfirmationSession
{
    public function __construct(private Passwords $passwords, private ClockInterface $clock)
    {
    }

    /** @return Identity|null Start a new session ID only after successful authentication. */
    public function login(SessionInterface $session, string $id, #[\SensitiveParameter] string $password): ?array
    {
        $revision = $this->passwords->verify($id, $password);
        if (null === $revision) {
            return null;
        }
        if (!$session->invalidate()) {
            throw new ToolFailure('session_unavailable', 503);
        }
        $owner = ['id' => $id, 'revision' => $revision];
        $session->set('owner', $owner);
        $this->touch($session);

        return $owner;
    }

    /** @return Identity|null Expire idle sessions on access even if the session file still exists. */
    public function owner(SessionInterface $session, int $ttl): ?array
    {
        $owner = $session->get('owner');
        if (!$owner) {
            return null;
        }
        if (
            $session->get('last_seen', 0) + $ttl <= $this->clock->now()->getTimestamp()
            || $owner['revision'] !== $this->passwords->current($owner['id'])
        ) {
            $session->invalidate();

            return null;
        }

        return $owner;
    }

    /** Extend the idle window only for an authenticated visit or decision. */
    public function touch(SessionInterface $session): void
    {
        $session->set('last_seen', $this->clock->now()->getTimestamp());
    }

    /** Bind a decision to this browser and the exact code that the user reviewed. */
    public static function csrf(SessionInterface $session, string $code = ''): string
    {
        if (!$session->has('csrf')) {
            $session->set('csrf', random_bytes(32));
        }

        return hash_hmac('sha256', $code, $session->get('csrf'));
    }
}
