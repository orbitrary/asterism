<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\BrowserFlow;
use App\Access\Principal;
use App\Access\Sessions;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\InvalidConfiguration;
use App\Identity\IdentityFailure;
use App\Identity\Providers;
use App\OAuth\OAuthFailure;
use App\OAuth\Parameters;
use App\OAuth\Registration;
use App\OAuth\Server;
use App\Storage\StorageFailure;
use App\Storage\Vault;
use App\Transport\HtmlPage;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Ask for per-client consent before starting any third-party identity flow. */
final readonly class AuthorizationController
{
    public function __construct(
        private HtmlPage $page,
        private ConfigLoader $loader,
        private Vault $vault,
        private Server $server,
        private BrowserFlow $flow,
        private Providers $providers,
        private Sessions $sessions,
        #[Target('gateway')] private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** Return local errors until the entire client and callback binding has been established. */
    #[Route('/oauth/authorize', name: 'authorize', methods: ['GET'])]
    #[Route('/oauth/consent', name: 'consent', methods: ['POST'])]
    #[Route('/oauth/callback', name: 'callback', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        try {
            $response = $this->process($request);
        } catch (OAuthFailure | IdentityFailure) {
            $response = $this->error('authorization.failed', 'authorization.restart', 400);
        } catch (StorageFailure | InvalidConfiguration) {
            $response = $this->error('authorization.unavailable', 'authorization.retry', 503);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set(
            'Content-Security-Policy',
            "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; "
            . "frame-ancestors 'none'; base-uri 'none'"
        );
        $response->headers->set(
            'Referrer-Policy',
            'authorize' === $request->attributes->get('_route') ? 'origin' : 'no-referrer'
        );
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /** Keep local sign-in errors free of client input and provider details. */
    private function error(string $heading, string $message, int $status): Response
    {
        return new Response($this->page->render('authorization-error.html.twig', [
            'heading' => $heading,
            'message' => $message,
        ]), $status);
    }

    /** Use a configured origin. Never build authorization URLs from an incoming Host header. */
    private function process(Request $request): Response
    {
        $config = $this->loader->load();
        $security = $config->security;
        if (!$security->provider || $request->getSchemeAndHttpHost() !== $security->origin) {
            return new Response('', 404);
        }
        if (!$this->limiter->create($request->getClientIp())->consume()->isAccepted()) {
            return $this->error('authorization.throttled', 'authorization.retry', 429);
        }
        $params = Parameters::read($request);

        return match ($request->attributes->get('_route')) {
            'authorize' => $this->authorize($params, $config),
            'consent' => $this->consent($request, $params, $config),
            'callback' => $this->callback($request, $params, $config),
            default => new Response('', 404),
        };
    }

    /**
     * Client names and URIs are untrusted registration data. Escape both as text.
     *
     * @param array<string, string> $query
     */
    private function authorize(array $query, GatewayConfig $config): Response
    {
        $settings = $config->security;
        Registration::requireRedirect($query['redirect_uri'] ?? null, $settings->redirectHosts);
        $this->server->validate($query, $settings->resource());
        $client = $this->vault->get('clients', $query['client_id']) ?? throw new OAuthFailure('invalid_client');
        $csrf = bin2hex(random_bytes(32));
        $response = new Response($this->page->render('consent.html.twig', [
            'name' => $client['client_name'],
            'redirect' => $query['redirect_uri'],
            'csrf' => $csrf,
            'ldap' => 'ldap' === $settings->provider['type'],
        ]));
        $response->headers->setCookie($this->flow->start(BrowserFlow::CONSENT, $csrf, $settings, $query));

        return $response;
    }

    /**
     * LDAP authenticates inline. A remote provider receives a fresh state only after approval.
     *
     * @param array<string, string> $form
     */
    private function consent(Request $request, #[\SensitiveParameter] array $form, GatewayConfig $config): Response
    {
        $settings = $config->security;
        if ($request->headers->get('Origin') !== $settings->origin) {
            throw new OAuthFailure('invalid_request');
        }
        $query = $this->flow->consume($request, BrowserFlow::CONSENT, $form['csrf'] ?? '', $settings);
        if ('allow' !== ($form['decision'] ?? null)) {
            return new RedirectResponse(
                $this->server->complete($query, $settings->resource(), '', false, $settings->origin),
                303
            );
        }
        $this->server->validate($query, $settings->resource());
        if ('ldap' === $settings->provider['type']) {
            $principal = $this->providers->ldap($settings->provider, $form['username'] ?? '', $form['password'] ?? '');

            return $this->approve($config, $query, $principal);
        }

        $state = bin2hex(random_bytes(32));
        $login = $this->providers->begin($settings->provider, $settings->origin . '/oauth/callback', $state);
        $response = new RedirectResponse($login['url'], 303);
        $response->headers->setCookie($this->flow->start(BrowserFlow::CALLBACK, $state, $settings, [
            'query' => $query, 'context' => $login['context'],
        ]));

        return $response;
    }

    /**
     * Consume state before code exchange so a failed callback cannot be replayed.
     *
     * @param array<string, string> $params
     */
    private function callback(Request $request, #[\SensitiveParameter] array $params, GatewayConfig $config): Response
    {
        $settings = $config->security;
        $flow = $this->flow->consume($request, BrowserFlow::CALLBACK, $params['state'] ?? '', $settings);
        if (
            isset($params['error'])
            || !isset($params['code'])
            || (isset($params['iss']) && $params['iss'] !== $settings->provider['issuer'])
        ) {
            throw new OAuthFailure('invalid_request');
        }
        $user = $this->providers->finish(
            $settings->provider,
            $settings->origin . '/oauth/callback',
            $params['code'],
            $flow['context'],
        );

        return $this->approve($config, $flow['query'], $user);
    }

    /**
     * The browser can confirm later credential changes. Only the registered client receives a code.
     *
     * @param array<string, string> $query
     */
    private function approve(GatewayConfig $config, array $query, #[\SensitiveParameter] Principal $principal): Response
    {
        $id = $this->sessions->open($principal, $config);
        $uri = $this->server->complete($query, $config->security->resource(), $id, true, $config->security->origin);
        $response = new RedirectResponse($uri, 303);
        $response->headers->setCookie(BrowserFlow::cookie(Sessions::COOKIE, $id));

        return $response;
    }
}
