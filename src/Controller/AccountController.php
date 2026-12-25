<?php

declare(strict_types=1);

namespace App\Controller;

use App\Account\Account;
use App\Account\Accounts;
use App\Account\BrowserSession;
use App\Account\Clients;
use App\Account\Passwords;
use App\Account\PersonalCatalog;
use App\Catalog\Catalog;
use App\Configuration\GatewayConfig;
use App\Confirmation\Approvals;
use App\Credentials\Resolver;
use App\Discovery\Discovery;
use App\Gateway\ToolFailure;
use App\Logging\EventLog;
use App\Transport\Portal;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Self-service never takes a user identifier from a request. */
final readonly class AccountController
{
    public function __construct(
        private Portal $portal,
        private BrowserSession $browser,
        private Accounts $accounts,
        private Passwords $passwords,
        private Clients $clients,
        private Approvals $approvals,
        private Discovery $discovery,
        private Resolver $resolver,
        private EventLog $events,
        #[Target('confirmation_login')] private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** Keep password replacement independent of catalog availability. */
    #[Route('/account', name: 'portal_account', methods: ['GET', 'POST'])]
    #[Route('/account/password', name: 'portal_password', methods: ['GET', 'POST'])]
    #[Route('/account/access', name: 'portal_access', methods: ['GET', 'POST'])]
    public function __invoke(#[\SensitiveParameter] Request $request): Response
    {
        return $this->portal->handle($request, fn ($config, $user) => match ($request->attributes->get('_route')) {
            'portal_password' => $this->password($request, $user),
            'portal_access' => $this->access($request, $config, $user),
            default => $this->account($request, $user),
        }, 'account');
    }

    /** A reset session may set only a password and must choose a value different from APP_SECRET. */
    private function password(Request $request, Account $user): Response
    {
        $reset = $this->browser->resetting($request->getSession());
        $current = !$reset && $user->hasPassword();
        $error = null;
        if ($request->isMethod('POST')) {
            $form = $request->request;
            try {
                $this->throttle($user);
                if ($current && !$user->matches($form->getString('current'))) {
                    throw new \DomainException('login_failed');
                }
                $hash = $this->passwords->hash($form->getString('password'), $form->getString('repeat'));
                $user = $this->accounts->password($user, $hash);
                $this->events->record('account', 'password_changed', ['principal' => $user->principal()->key()]);

                return $this->browser->start($request->getSession(), $user);
            } catch (\DomainException $failure) {
                $error = $failure->getMessage();
            }
        }

        return $this->portal->render($request, 'account/password', [
            'user' => $user, 'reset' => $reset, 'current' => $current, 'error' => $error,
        ], $error ? 400 : 200);
    }

    /** Reveal the new key exactly once. Subsequent visits can only show whether it exists. */
    private function account(Request $request, Account $user): Response
    {
        $form = $request->request;
        $key = null;
        if ($request->isMethod('POST')) {
            $action = $form->getString('action');
            switch ($action) {
                case 'email':
                    $this->throttle($user);
                    $changed = $this->passwords->email($user, $form->getString('email'), $form->getString('current'));

                    return $changed ? $this->browser->start($request->getSession(), $changed)
                        : $this->portal->message('check_mail');
                case 'client':
                    $this->clients->revoke($user, $form->getString('client'));
                    break;
                case 'generate':
                case 'revoke':
                    $key = $this->accounts->key($user, $form->getBoolean('admin'), 'revoke' === $action);
                    $user = $this->accounts->require($user->id);
                    break;
                default:
                    throw new \DomainException('access_denied');
            }
            $this->events->record('account', $action, ['principal' => $user->principal()->key()]);
            if (!$key) {
                return new RedirectResponse('/account', 303);
            }
        }

        return $this->portal->render($request, 'account/profile', [
            'user' => $user, 'clients' => $this->clients->names($user), 'key' => $key,
        ]);
    }

    /** Show the gateway's actual policy decisions and let the owner withdraw remembered answers. */
    private function access(Request $request, GatewayConfig $config, Account $user): Response
    {
        $profile = $this->browser->profile($request->getSession(), $config, $user);
        $caller = $user->principal($profile);
        $query = $request->query;
        $catalog = new PersonalCatalog(new Catalog($caller, $config, $this->discovery, $this->resolver));
        if ($request->isMethod('POST')) {
            $item = $request->request->getString('item');
            match ($request->request->getString('action')) {
                'withdraw' => $this->approvals->withdraw($caller->key(), $user->revision, $item),
                'block' => $catalog->includes($item) ? $this->accounts->restrict($user, $item, false)
                    : throw new \DomainException('access_denied'),
                'restore' => $this->accounts->restrict($user, $item, true),
                default => throw new \DomainException('access_denied'),
            };
            $filters = array_intersect_key($query->all(), array_flip(['connection', 'search', 'page']));

            return new RedirectResponse('/account/access' . ($filters ? '?' . http_build_query($filters) : ''), 303);
        }

        return $this->portal->render($request, 'account/access', [
            'user' => $user,
            'remembered' => $this->approvals->remembered($caller->key(), $user->revision),
        ] + $catalog->page($query->getString('connection'), $query->getString('search'), $query->getInt('page', 1)));
    }

    /** Bound password checks and outgoing mail per account. */
    private function throttle(Account $user): void
    {
        if (!$this->limiter->create('account-' . $user->id)->consume()->isAccepted()) {
            throw new \DomainException('throttled');
        }
    }
}
