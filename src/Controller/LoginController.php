<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\BrowserFlow;
use App\Access\Principal;
use App\Access\Sessions;
use App\Account\Account;
use App\Account\Accounts;
use App\Account\BrowserSession;
use App\Account\Passwords;
use App\Account\Verification;
use App\Configuration\GatewayConfig;
use App\Identity\IdentityFailure;
use App\Identity\Providers;
use App\Logging\EventLog;
use App\OAuth\Parameters;
use App\Transport\Portal;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Authenticate once for the personal area, administration, consent and tool confirmation. */
final readonly class LoginController
{
    public function __construct(
        private Portal $portal,
        private Passwords $passwords,
        private Accounts $accounts,
        private BrowserSession $browser,
        private Verification $verification,
        private Providers $providers,
        private BrowserFlow $flow,
        private Sessions $sessions,
        private EventLog $events,
        #[Target('confirmation_login')] private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** The callback uses the same PKCE, nonce, issuer and single-use state checks as client authorization. */
    #[Route('/login', name: 'portal_login', methods: ['GET', 'POST'])]
    #[Route('/login/sso', name: 'portal_sso', methods: ['GET'])]
    #[Route('/login/callback', name: 'portal_callback', methods: ['GET'])]
    #[Route('/logout', name: 'portal_logout', methods: ['POST'])]
    #[Route('/register', name: 'portal_register', methods: ['GET', 'POST'])]
    #[Route('/verify', name: 'portal_verify', methods: ['GET', 'POST'])]
    public function __invoke(#[\SensitiveParameter] Request $request): Response
    {
        return $this->portal->handle($request, fn ($config, $user) => $this->dispatch($request, $config, $user));
    }

    /** Throttle expensive sign-ins and outbound messages before processing credentials. */
    private function dispatch(Request $request, GatewayConfig $config, ?Account $user): Response
    {
        $route = $request->attributes->get('_route');
        if ('portal_logout' === $route) {
            $request->getSession()->invalidate();

            return new RedirectResponse('/login', 303);
        }
        if ($request->isMethod('POST') || 'portal_sso' === $route) {
            $limit = $this->limiter->create('portal-' . $request->getClientIp())->consume();
            if (!$limit->isAccepted()) {
                return $this->portal->message('throttled', 429);
            }
        }
        if ('portal_verify' === $route) {
            if ($request->isMethod('POST')) {
                $this->verification->confirm($request->request->getString('token'));

                return $this->portal->message('verified');
            }

            return $this->portal->render($request, 'account/verify', ['token' => $request->query->getString('token')]);
        }
        if ($user) {
            return new RedirectResponse('/account', 303);
        }
        if (in_array($route, ['portal_sso', 'portal_callback'], true)) {
            return $this->sso($request, $config);
        }
        $register = 'portal_register' === $route;
        if ($register && !$this->passwords->registration()) {
            return $this->portal->message('access_denied', 403);
        }
        if ($request->isMethod('POST')) {
            return $this->submit($request, $config, $register);
        }

        return $this->form($request, $config, $register);
    }

    /** Passwords and proof tokens are never rendered into a failed login. */
    private function form(Request $request, GatewayConfig $config, bool $register, ?string $error = null): Response
    {
        return $this->portal->render($request, 'account/login', [
            'register' => $register, 'registration' => $this->passwords->registration(),
            'provider' => $config->security->provider['type'] ?? null, 'error' => $error,
        ], $error ? 401 : 200);
    }

    /** Never automatically promote a newly registered or linked account. */
    private function submit(Request $request, GatewayConfig $config, bool $register): Response
    {
        $form = $request->request;
        $email = $form->getString('email');
        $password = $form->getString('password');
        try {
            if ($register) {
                $this->passwords->register($email, $password, $form->getString('repeat'));

                return $this->portal->message('registered');
            }
            if ('resend' === $form->get('action')) {
                $user = $this->accounts->find('email', Accounts::email($email));
                if ($user && $user->mustVerify && !$user->verified && $user->matches($password)) {
                    $this->verification->request('register', $user->email, $user);
                }

                return $this->portal->message('registered');
            }
            if ('ldap' === $form->get('action') && 'ldap' === ($config->security->provider['type'] ?? null)) {
                $identity = $this->providers->ldap(
                    $config->security->provider,
                    $form->getString('username'),
                    $password,
                );

                return $this->external($request, $config, $identity);
            }
            [$user, $reset] = $this->passwords->login($email, $password);
            $this->events->record('account', $reset ? 'recovery' : 'login', ['principal' => $user->principal()->key()]);

            return $this->browser->start($request->getSession(), $user, $reset);
        } catch (\DomainException | IdentityFailure $error) {
            $this->events->record('account', 'login_failed');
            $message = $error instanceof \DomainException ? $error->getMessage() : 'login_failed';

            return $this->form($request, $config, $register, $message);
        }
    }

    /** Use a separate callback and cookie-bound state for the browser login. */
    private function sso(Request $request, GatewayConfig $config): Response
    {
        $settings = $config->security;
        $provider = $settings->provider;
        if (!$provider || 'ldap' === $provider['type']) {
            throw new IdentityFailure();
        }
        $callback = $settings->origin . '/login/callback';
        if ('portal_sso' === $request->attributes->get('_route')) {
            $state = bin2hex(random_bytes(32));
            $login = $this->providers->begin($provider, $callback, $state);
            $redirect = new RedirectResponse($login['url'], 303);
            $redirect->headers->setCookie($this->flow->start(BrowserFlow::CALLBACK, $state, $settings, [
                'query' => [], 'context' => $login['context'],
            ]));

            return $redirect;
        }
        $params = Parameters::read($request);
        $flow = $this->flow->consume($request, BrowserFlow::CALLBACK, $params['state'] ?? '', $settings);
        if (isset($params['error']) || ($params['iss'] ?? $provider['issuer']) !== $provider['issuer']) {
            throw new IdentityFailure();
        }
        $profile = $this->providers->finish($provider, $callback, $params['code'] ?? '', $flow['context']);

        return $this->external($request, $config, $profile);
    }

    /** Retain the provider token only in a time-limited, encrypted session. */
    private function external(
        Request $request,
        GatewayConfig $config,
        #[\SensitiveParameter] Principal $profile,
    ): Response {
        $user = $this->verification->external($profile);
        if (!$user || !$user->active()) {
            return $this->portal->message($user ? 'pending' : 'check_mail', 403);
        }
        $user = $this->accounts->synchronize($user, $profile, $config->knownGroups);
        $id = $this->sessions->open($profile, $config);
        $this->events->record('account', 'sso', ['principal' => $user->principal()->key()]);

        return $this->browser->start($request->getSession(), $user, external: $id);
    }
}
