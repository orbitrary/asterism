<?php

declare(strict_types=1);

namespace App\Account;

use App\Access\Principal;
use App\Access\Sessions;
use App\Configuration\GatewayConfig;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/** A browser proof cannot authorize bearer requests. Recheck role and revision on each page. */
final readonly class BrowserSession
{
    public function __construct(private Accounts $accounts, private Sessions $sessions)
    {
    }

    /** Regenerate the session ID and CSRF seed at every change of identity or security level. */
    public function start(
        SessionInterface $session,
        Account $user,
        bool $reset = false,
        ?string $external = null,
    ): RedirectResponse {
        $next = $session->get('resume', '/account');
        if (!$session->invalidate()) {
            throw new \DomainException('login_failed');
        }
        $session->set('account', [$user->id, $user->revision, $reset, $external]);
        $session->set('last', time());
        if ($reset) {
            $session->set('resume', $next);
            $next = '/account/password';
        }

        return new RedirectResponse($next, 303);
    }

    /** Only controller-selected internal routes can be resumed after login. */
    public function login(Request $request): RedirectResponse
    {
        $path = $request->getPathInfo();
        if ($request->isMethod('GET') && in_array($path, ['/oauth/authorize', '/confirm'], true)) {
            $request->getSession()->set('resume', $path . '?' . $request->server->get('QUERY_STRING', ''));
        } elseif (str_starts_with($path, '/admin')) {
            $request->getSession()->set('resume', '/admin');
        }

        return new RedirectResponse('/login', 303);
    }

    public function resetting(SessionInterface $session): bool
    {
        return $session->get('account')[2] ?? false;
    }

    /** Return the active account, including a reset session only on its password page. */
    public function current(Request $request, GatewayConfig $config, bool $passwordPage = false): ?Account
    {
        return $this->identity($request, $config, $passwordPage)['account'] ?? null;
    }

    /** Keep the account's stable ownership and the provider proof validated for this request. */
    public function principal(Request $request, GatewayConfig $config): ?Principal
    {
        $identity = $this->identity($request, $config);

        return $identity ? $identity['account']->principal($identity['profile']) : null;
    }

    /**
     * An expired external proof ends the session. Only local sign-ins may have a null profile.
     *
     * @return array{account: Account, profile: ?Principal}|null
     */
    public function identity(Request $request, GatewayConfig $config, bool $passwordPage = false): ?array
    {
        $session = $request->getSession();
        if (!$state = $session->get('account')) {
            return null;
        }
        [$id, $revision, $reset, $external] = $state;
        $account = $this->accounts->find('id', $id);
        $profile = null;
        if (
            !$account?->active() || $revision !== $account->revision
            || $session->get('last', 0) + $config->confirmation->sessionTtl <= time()
            || (null !== $external && !($profile = $this->profile($external, $config, $account)))
        ) {
            $session->invalidate();

            return null;
        }
        if ($reset && !$passwordPage) {
            return null;
        }
        $session->set('last', time());

        return ['account' => $account, 'profile' => $profile];
    }

    /** Restore the external subject only from the encrypted, short-lived provider session. */
    private function profile(#[\SensitiveParameter] string $id, GatewayConfig $config, Account $user): ?Principal
    {
        $principal = $this->sessions->resolve($id, $config);

        return $principal && $principal->key() === $user->external
            && strtolower($principal->email ?? '') === $user->email ? $principal : null;
    }

    /** Generate a session-bound form token. */
    public static function csrf(SessionInterface $session): string
    {
        if (!$session->has('portal.csrf')) {
            $session->set('portal.csrf', bin2hex(random_bytes(32)));
        }

        return $session->get('portal.csrf');
    }

    /** Refuse cross-origin, stale and method-overridden submissions before reading any state change. */
    public static function check(Request $request): bool
    {
        $origin = $request->headers->get('Origin');
        $token = $request->request->all()['csrf'] ?? '';

        return 'POST' === $request->getRealMethod() && is_string($token)
            && hash_equals(self::csrf($request->getSession()), $token)
            && 'same-origin' === $request->headers->get('Sec-Fetch-Site', 'same-origin')
            && (null === $origin || $origin === $request->getSchemeAndHttpHost()
                || ('null' === $origin && 'same-origin' === $request->headers->get('Sec-Fetch-Site')));
    }
}
