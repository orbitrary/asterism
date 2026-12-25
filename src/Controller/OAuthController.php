<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Sessions;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\InvalidConfiguration;
use App\OAuth\Metadata;
use App\OAuth\OAuthFailure;
use App\OAuth\Parameters;
use App\OAuth\Registration;
use App\OAuth\Server;
use App\Storage\StorageFailure;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Serve public OAuth metadata and non-interactive client requests on the configured HTTPS origin. */
final readonly class OAuthController
{
    public function __construct(
        private ConfigLoader $config,
        private Server $server,
        private Registration $registration,
        private Sessions $sessions,
        #[Target('gateway')] private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** Never cache registration, token or error responses. */
    #[Route('/.well-known/oauth-protected-resource', name: 'oauth_resource', methods: ['GET'])]
    #[Route('/.well-known/oauth-protected-resource/mcp', name: 'oauth_mcp', methods: ['GET'])]
    #[Route('/.well-known/oauth-authorization-server', name: 'oauth_server', methods: ['GET'])]
    #[Route('/oauth/register', name: 'oauth_register', methods: ['POST'])]
    #[Route('/oauth/token', name: 'oauth_token', methods: ['POST'])]
    #[Route('/oauth/revoke', name: 'oauth_revoke', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (OAuthFailure $error) {
            $response = new JsonResponse(['error' => $error->getMessage()], 400);
        } catch (StorageFailure | InvalidConfiguration) {
            $response = new JsonResponse(['error' => 'temporarily_unavailable'], 503, ['Retry-After' => '5']);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    /** Check the deployment and rate limit before parsing user-controlled documents. */
    private function dispatch(Request $request): Response
    {
        $limit = $this->limiter->create($request->getClientIp())->consume();
        if (!$limit->isAccepted()) {
            $wait = max(1, $limit->getRetryAfter()->getTimestamp() - time());

            return new JsonResponse(['error' => 'temporarily_unavailable'], 429, ['Retry-After' => $wait]);
        }
        $config = $this->config->load();
        $security = $config->security;
        if (!$security->enabled() || !$request->isSecure() || $security->origin !== $request->getSchemeAndHttpHost()) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }
        if ($request->isMethod('POST') && $request->headers->has('Authorization')) {
            throw new OAuthFailure('invalid_client');
        }

        return match ($request->attributes->get('_route')) {
            'oauth_resource', 'oauth_mcp' => new JsonResponse(Metadata::resource($security)),
            'oauth_server' => new JsonResponse(Metadata::server($security->origin)),
            'oauth_register' => new JsonResponse($this->registration->create($request, $security), 201),
            'oauth_token' => $this->token(Parameters::read($request), $config),
            'oauth_revoke' => $this->revoke(Parameters::read($request)),
            default => new JsonResponse(['error' => 'not_found'], 404),
        };
    }

    /**
     * A provider session may have expired between consent and exchange or during a refresh.
     *
     * @param array<string, string> $form
     */
    private function token(#[\SensitiveParameter] array $form, GatewayConfig $config): Response
    {
        if ('authorization_code' === ($form['grant_type'] ?? null)) {
            Registration::requireRedirect($form['redirect_uri'] ?? null, $config->security->redirectHosts);
        }
        $resource = $config->security->resource();
        $tokens = $this->server->token($form, $resource);
        $session = $this->server->session($tokens['access_token'], $resource);
        if (null === $session || null === $this->sessions->resolve($session, $config)) {
            $this->server->revoke($tokens['access_token'], $form['client_id']);
            throw new OAuthFailure('invalid_grant');
        }
        $this->registration->renew($form['client_id']);

        return new JsonResponse($tokens);
    }

    /**
     * The same empty 200 response covers revocation, expired tokens and client mismatches.
     *
     * @param array<string, string> $form
     */
    private function revoke(#[\SensitiveParameter] array $form): Response
    {
        if ('' === ($form['client_id'] ?? '') || isset($form['client_secret']) || isset($form['client_assertion'])) {
            throw new OAuthFailure('invalid_client');
        }
        if ('' === ($form['token'] ?? '')) {
            throw new OAuthFailure('invalid_request');
        }
        $this->server->revoke($form['token'], $form['client_id']);

        return new Response();
    }
}
