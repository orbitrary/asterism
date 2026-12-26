<?php

declare(strict_types=1);

namespace App\Transport;

use App\Access\Principal;
use App\Account\BrowserSession;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\InvalidConfiguration;
use App\Identity\IdentityFailure;
use App\OAuth\OAuthFailure;
use App\Storage\StorageFailure;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Common HTTPS, CSRF, account and administrator gates for the interactive routes. */
final readonly class Portal
{
    public function __construct(private ConfigLoader $config, private BrowserSession $browser, private HtmlPage $page)
    {
    }

    /** @param callable(GatewayConfig,?\App\Account\Account,?Principal):Response $show */
    public function handle(Request $request, callable $show, string $level = 'public'): Response
    {
        try {
            $response = $this->dispatch($request, $show, $level);
        } catch (IdentityFailure | OAuthFailure) {
            $response = $this->message('login_failed', 401);
        } catch (StorageFailure | \PDOException | InvalidConfiguration) {
            $response = $this->message('unavailable', 503);
        } catch (\DomainException $error) {
            $response = $this->message($error->getMessage(), 400);
        }
        $response->headers->add([
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; "
                . "img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
        ]);

        return $response;
    }

    /** Do not accept client-supplied return URLs. A password reset grants access to one page only. */
    private function dispatch(Request $request, callable $show, string $level): Response
    {
        $config = $this->config->load();
        $origin = $config->security->origin;
        if (!$request->isSecure() || ($origin && $request->getSchemeAndHttpHost() !== $origin)) {
            return $this->message('https', 403);
        }
        if ($request->isMethod('POST') && !BrowserSession::check($request)) {
            return $this->message('invalid_csrf', 403);
        }
        $password = 'portal_password' === $request->attributes->get('_route');
        $identity = $this->browser->identity($request, $config, $password);
        $user = $identity['account'] ?? null;
        if (
            !$password && $this->browser->resetting($request->getSession())
            && 'portal_logout' !== $request->attributes->get('_route')
        ) {
            return new RedirectResponse('/account/password', 303);
        }
        if ('public' !== $level && !$user) {
            return $this->browser->login($request);
        }
        if ('admin' === $level && 'admin' !== $user?->role) {
            return $this->message('access_denied', 403);
        }

        return $show($config, $user, $user?->principal($identity['profile']));
    }

    /** @param array<string,mixed> $context */
    public function render(Request $request, string $name, array $context = [], int $status = 200): Response
    {
        $session = $request->getSession();
        $context += [
            'csrf' => BrowserSession::csrf($session), 'notice' => $session->remove('notice'),
            'notice_count' => $session->remove('notice_count'),
        ];

        return new Response($this->page->render($name . '.html.twig', $context), $status);
    }

    /** Display only translated public messages. */
    public function message(string $code, int $status = 200): Response
    {
        return new Response($this->page->render('account/message.html.twig', ['message' => $code]), $status);
    }
}
