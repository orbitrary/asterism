<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Sessions;
use App\Catalog\Catalog;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\InvalidConfiguration;
use App\Credentials\PersonalTokens;
use App\Discovery\Discovery;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
use App\Transport\HtmlPage;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Collect personal credentials outside the chat and the API transports. Never echo submitted fields. */
final readonly class CredentialController
{
    private const COOKIE = '__Host-asterism-credentials';
    private const MAX_BODY = 65_536;

    public function __construct(
        private ConfigLoader $config,
        private Sessions $sessions,
        private Discovery $discovery,
        private PersonalTokens $tokens,
        #[Target('gateway')] private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** Apply the same response protections to rejected requests and successful submissions. */
    #[Route('/credentials', name: 'credentials', methods: ['GET', 'POST'])]
    public function __invoke(#[\SensitiveParameter] Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (InvalidConfiguration | StorageFailure) {
            $response = $this->message('Credential storage is unavailable. Try again later.', 503);
        } catch (ToolFailure $error) {
            $response = $this->message(match ($error->getMessage()) {
                'invalid_credential_code' =>
                    'The code is invalid or expired. Request a new code through the user tool.',
                'invalid_upstream_credential' => 'Check the credential format required by this service.',
                'unauthorized' => 'Sign in through Asterism or enter a valid local Asterism API key.',
                default => 'The request could not be completed. Check the service and reopen the form.',
            }, $error->status);
        }
        $response->headers->add([
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; "
                . "base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        return $response;
    }

    /** Require the configured HTTPS host even for the blank form. Never accept parameters in a URL. */
    private function dispatch(#[\SensitiveParameter] Request $request): Response
    {
        $limit = $this->limiter->create($request->getClientIp())->consume();
        if (!$limit->isAccepted()) {
            $response = $this->message('Too many requests. Try again later.', 429);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }
        $config = $this->config->load();
        $origin = $config->security->origin;
        if (
            !$origin
            || !$request->isSecure()
            || $request->getSchemeAndHttpHost() !== $origin
            || $request->query->count()
        ) {
            throw new ToolFailure('unavailable', 404);
        }
        if ('POST' === $request->getRealMethod()) {
            $this->submit($request, $config);
            $response = $this->message('Credential saved. You can close this page and return to your client.', 200);
            $response->headers->clearCookie(
                self::COOKIE,
                secure: true,
                httpOnly: true,
                sameSite: Cookie::SAMESITE_STRICT,
            );

            return $response;
        }

        return $this->form();
    }

    /** A host-only random cookie binds the hidden field to this browser without server-side sessions. */
    private function form(): Response
    {
        $csrf = bin2hex(random_bytes(32));
        $response = new Response(HtmlPage::Credential->render(['{{csrf}}' => $csrf]));
        $response->headers->setCookie(Cookie::create(
            self::COOKIE,
            $csrf,
            time() + PersonalTokens::LIFETIME,
            secure: true,
            sameSite: Cookie::SAMESITE_STRICT
        ));

        return $response;
    }

    /** An explicit local key always takes precedence. Incorrect keys never fall through to a browser login. */
    private function submit(#[\SensitiveParameter] Request $request, GatewayConfig $config): void
    {
        $type = strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0]));
        if ('application/x-www-form-urlencoded' !== $type) {
            throw new ToolFailure('expected_form', 415);
        }
        if (
            $request->headers->get('Content-Length', '0') > self::MAX_BODY
            || strlen(stream_get_contents($request->getContent(true), self::MAX_BODY + 1)) > self::MAX_BODY
        ) {
            throw new ToolFailure('request_too_large', 413);
        }
        $form = $request->request->all();
        foreach ($form as $key => $value) {
            if (!in_array($key, ['csrf', 'service', 'code', 'token', 'key'], true) || !is_string($value)) {
                throw new ToolFailure('invalid_form');
            }
        }
        $this->checkOrigin($request, $config->security->origin, $form['csrf'] ?? '');
        $caller = '' === ($form['key'] ?? '') ? $this->sessions->browser($request, $config)
            : $config->authenticate('Bearer ' . $form['key']);
        if (!$caller) {
            throw new ToolFailure('unauthorized', 401);
        }
        $service = (new Catalog($caller, $config, $this->discovery))->personal($form['service'] ?? '');
        $this->tokens->save($caller, $service, $form['code'] ?? '', $form['token'] ?? '');
    }

    /** Native forms under no-referrer can send Origin: null. Require same-origin fetch metadata in that case. */
    private function checkOrigin(
        #[\SensitiveParameter] Request $request,
        string $expected,
        #[\SensitiveParameter] string $token,
    ): void {
        $cookie = $request->cookies->all()[self::COOKIE] ?? null;
        $origin = $request->headers->get('Origin');
        $site = $request->headers->get('Sec-Fetch-Site');
        if (
            (null !== $site && 'same-origin' !== $site)
            || ($origin !== $expected && !('null' === $origin && 'same-origin' === $site))
            || !is_string($cookie) || 64 !== strlen($token) || !hash_equals($cookie, $token)
        ) {
            throw new ToolFailure('invalid_form_origin', 403);
        }
    }

    /** Render fixed messages only. The response never contains the original form or its data. */
    private function message(string $message, int $status): Response
    {
        return new Response(HtmlPage::CredentialResult->render([
            '{{message}}' => $message,
            '{{state}}' => 200 === $status ? 'ready' : 'unavailable',
        ]), $status);
    }
}
