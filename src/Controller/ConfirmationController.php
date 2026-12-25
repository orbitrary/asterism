<?php

declare(strict_types=1);

namespace App\Controller;

use App\Account\BrowserSession;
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
        private HtmlPage $page,
        private ConfigLoader $config,
        private Vault $vault,
        private Approvals $approvals,
        private ConfirmationSession $sessions,
        private BrowserSession $browser,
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
            $response = $this->error('confirmation.unavailable', 503);
        } catch (ToolFailure $error) {
            $response = $this->error(match ($error->getMessage()) {
                'invalid_duration' => 'confirmation.duration',
                'invalid_confirmation' => 'confirmation.expired',
                default => 'confirmation.failed',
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

            return $config->security->accounts ? $this->browser->login($request) : $this->login($session, '', '');
        }
        if ($config->security->accounts) {
            $user = $this->browser->current($request, $config);
            if (!$user) {
                return $this->browser->login($request);
            }
            $id = $user->principal()->key();
            if ($id !== ($fields['id'] ?? $id) || 'login' === $action) {
                throw new ToolFailure('invalid_confirmation', 403);
            }

            return $this->authenticated($session, $user->revision, $id, $fields['code'] ?? '', $fields);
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
        $response = $this->error('confirmation.throttled', 429);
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
        $message = 'confirmation.prompt';
        $scope = null;
        $minutes = 0;
        if ('approve' === $action || 'deny' === $action) {
            [$scope, $minutes] = ConfirmationForm::duration($fields);
            $this->approvals->decide($id, $code, $revision, 'approve' === $action, $scope, $minutes);
            $message = 'approve' === $action ? 'confirmation.approved' : 'confirmation.denied';
        } elseif ('' !== $code) {
            return $this->review($session, $id, $code, $revision);
        }
        $this->sessions->touch($session);

        return new Response($this->page->render('confirmation-result.html.twig', [
            'id' => $id,
            'message' => $message,
            'scope' => $scope,
            'minutes' => $minutes,
            'csrf' => ConfirmationSession::csrf($session),
        ]));
    }

    /** Use the immutable server-side snapshot, including any arguments bound by an alias. */
    private function review(SessionInterface $session, string $id, string $code, string $revision): Response
    {
        $call = $this->approvals->details($id, $code, $revision);
        $this->sessions->touch($session);

        return new Response($this->page->render('confirmation.html.twig', [
            'id' => $id,
            'code' => $code,
            'csrf' => ConfirmationSession::csrf($session, $code),
            'tool' => $call['tool'],
            'service' => $call['service'],
            'description' => $call['description'],
            'arguments' => json_encode(
                json_decode($call['arguments'], flags: JSON_THROW_ON_ERROR),
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    | JSON_PRESERVE_ZERO_FRACTION
            ),
            'expires' => gmdate('H:i:s', $call['expires']),
        ]));
    }

    /** Show public link data only. Passwords never appear in browser responses. */
    private function login(SessionInterface $session, string $id, string $code, int $status = 200): Response
    {
        return new Response($this->page->render('confirmation-login.html.twig', [
            'csrf' => ConfirmationSession::csrf($session),
            'id' => $id,
            'code' => $code,
            'failed' => 401 === $status,
        ]), $status);
    }

    /** Only static text belongs on the unauthenticated error page. */
    private function error(string $message, int $status): Response
    {
        return new Response($this->page->render('authorization-error.html.twig', [
            'heading' => 'confirmation.title',
            'message' => $message,
        ]), $status);
    }
}
