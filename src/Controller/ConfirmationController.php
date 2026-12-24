<?php

declare(strict_types=1);

namespace App\Controller;

use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Confirmation\Approvals;
use App\Confirmation\ConfirmationForm;
use App\Confirmation\ConfirmationSession;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
use App\Storage\Vault;
use App\Transport\HtmlPage;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Let the owner review a pending tool call without executing it from the browser. */
final readonly class ConfirmationController
{
    public function __construct(
        private ConfigLoader $config,
        private Vault $vault,
        private Approvals $approvals,
        private ConfirmationSession $sessions,
        #[Target('confirmation_login')] private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** Keep confirmation codes, form inputs and tool data out of caches, redirects and referrers. */
    #[Route('/confirm', name: 'confirm', methods: ['GET', 'POST'])]
    public function __invoke(#[\SensitiveParameter] Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (InvalidConfiguration | StorageFailure) {
            $response = $this->error('Confirmation storage is unavailable. Try again later.', 503);
        } catch (ToolFailure $error) {
            $response = $this->error(match ($error->getMessage()) {
                'invalid_duration' => 'Choose a tool or connection and a positive number of minutes.',
                'invalid_confirmation' => 'This request is no longer available. Ask for a new link.',
                default => 'The request could not be completed. Reopen the confirmation link.',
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

    /** Accept only the configured HTTPS host. A link can open a review but cannot submit a decision. */
    private function dispatch(#[\SensitiveParameter] Request $request): Response
    {
        $config = $this->config->load();
        $origin = $config->security->origin;
        if (
            !$this->vault->configured() || !$origin || !$request->isSecure()
            || $request->getSchemeAndHttpHost() !== $origin
        ) {
            throw new ToolFailure('unavailable', 404);
        }
        $fields = ConfirmationForm::read($request, $origin);
        $session = $request->getSession();
        $action = $fields['action'] ?? 'open';
        if ('logout' === $action) {
            $session->invalidate();

            return $this->login($session, '', '');
        }
        if ('login' === $action && ($retry = $this->throttle($request))) {
            return $retry;
        }
        $owner = 'login' === $action
            ? $this->sessions->login($session, $fields['id'], $fields['password'])
            : $this->sessions->owner($session, $config->confirmation->sessionTtl);
        $id = $fields['id'] ?? $owner['id'] ?? '';
        $code = $fields['code'] ?? '';
        if (!$owner || $owner['id'] !== $id) {
            return $this->login($session, $id, $code, 'open' === $action ? 200 : 401);
        }

        return $this->authenticated($session, $owner['revision'], $id, $code, $fields);
    }

    /** Limit costly password checks without blocking signed-in users on the same connection. */
    private function throttle(Request $request): ?Response
    {
        $limit = $this->limiter->create($request->getClientIp())->consume();
        if ($limit->isAccepted()) {
            return null;
        }
        $response = $this->error('Too many sign-in attempts. Try again later.', 429);
        $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

        return $response;
    }

    /** @param array<string, string> $fields Only a reviewed call and a current session can record an answer. */
    private function authenticated(
        SessionInterface $session,
        string $revision,
        string $id,
        string $code,
        #[\SensitiveParameter] array $fields,
    ): Response {
        $action = $fields['action'] ?? 'open';
        $message = 'Enter a confirmation code to review a tool call.';
        if ('approve' === $action || 'deny' === $action) {
            [$scope, $minutes] = ConfirmationForm::duration($fields);
            $this->approvals->decide($id, $code, $revision, 'approve' === $action, $scope, $minutes);
            $message = 'approve' === $action ? 'Approved. This page did not run the tool.' : 'Request denied.';
            if ($scope) {
                $message .= " This answer applies to the $scope for $minutes minutes.";
            }
        } elseif ('' !== $code) {
            return $this->review($session, $id, $code, $revision);
        }
        $this->sessions->touch($session);

        return new Response(HtmlPage::ConfirmationResult->render([
            '{{id}}' => $id, '{{message}}' => $message, '{{csrf}}' => ConfirmationSession::csrf($session),
        ]));
    }

    /** Use the immutable server-side snapshot, including any arguments bound by an alias. */
    private function review(SessionInterface $session, string $id, string $code, string $revision): Response
    {
        $call = $this->approvals->details($id, $code, $revision);
        $this->sessions->touch($session);

        return new Response(HtmlPage::Confirmation->render([
            '{{id}}' => $id,
            '{{code}}' => $code,
            '{{csrf}}' => ConfirmationSession::csrf($session, $code),
            '{{tool}}' => $call['tool'],
            '{{service}}' => $call['service'],
            '{{description}}' => $call['description'],
            '{{arguments}}' => json_encode(
                json_decode($call['arguments'], flags: JSON_THROW_ON_ERROR),
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    | JSON_PRESERVE_ZERO_FRACTION
            ),
            '{{expires}}' => gmdate('H:i:s', $call['expires']),
        ]));
    }

    /** Show public link data only. Passwords never appear in browser responses. */
    private function login(SessionInterface $session, string $id, string $code, int $status = 200): Response
    {
        return new Response(HtmlPage::ConfirmationLogin->render([
            '{{csrf}}' => ConfirmationSession::csrf($session),
            '{{id}}' => $id,
            '{{code}}' => $code,
            '{{error}}' => 401 === $status ? 'Sign in again. Check your user ID and confirmation password.' : '',
        ]), $status);
    }

    /** Only static text belongs on the unauthenticated error page. */
    private function error(string $message, int $status): Response
    {
        return new Response(HtmlPage::AuthorizationError->render([
            '{{heading}}' => 'Tool confirmation', '{{message}}' => $message,
        ]), $status);
    }
}
