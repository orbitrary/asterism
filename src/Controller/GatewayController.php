<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Sessions;
use App\Catalog\Catalog;
use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Credentials\Resolver;
use App\Discovery\Discovery;
use App\Gateway\Gateway;
use App\Gateway\OpenApi;
use App\Gateway\ToolFailure;
use App\Storage\StorageFailure;
use App\Transport\McpTransport;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Authenticate both transports against one fresh configuration snapshot. */
final readonly class GatewayController
{
    public function __construct(
        private ConfigLoader $config,
        private McpTransport $mcp,
        private Gateway $gateway,
        private Discovery $discovery,
        private Sessions $sessions,
        private Resolver $resolver,
        #[Target('gateway')] private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** Fail closed on configuration errors and keep personal responses out of caches. */
    #[Route('/mcp', name: 'mcp', methods: ['GET', 'POST', 'DELETE'])]
    #[Route('/openapi.json', name: 'spec', methods: ['GET'])]
    #[Route('/api/{operation}', name: 'gateway', methods: ['POST'])]
    #[Route('/api/tools/{operation}', name: 'direct', methods: ['POST'])]
    public function __invoke(Request $request, ?string $operation = null): Response
    {
        try {
            $response = $this->dispatch($request, $operation);
        } catch (InvalidConfiguration | StorageFailure) {
            $response = new JsonResponse(['error' => 'invalid_configuration'], 503);
        } catch (ToolFailure $error) {
            $response = new JsonResponse($error->payload(), $error->status);
        }
        if (503 === $response->getStatusCode()) {
            $response->headers->set('Retry-After', '5');
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** Rate-limit before authentication to cover invalid credentials too. */
    private function dispatch(Request $request, ?string $operation): Response
    {
        $limit = $this->limiter->create($request->getClientIp())->consume();
        if (!$limit->isAccepted()) {
            $wait = max(1, $limit->getRetryAfter()->getTimestamp() - time());

            return new JsonResponse(['error' => 'rate_limited'], 429, ['Retry-After' => $wait]);
        }
        $config = $this->config->load();
        $caller = $this->sessions->authenticate($request, $config);
        if (!$caller) {
            $challenge = 'Bearer realm="Asterism"';
            if ($config->security->enabled()) {
                $challenge .= ', resource_metadata="' . $config->security->origin
                    . '/.well-known/oauth-protected-resource/mcp", scope="mcp"';
            }

            return new JsonResponse(['error' => 'unauthorized'], 401, ['WWW-Authenticate' => $challenge]);
        }
        if ($request->isMethod('POST') && strlen(stream_get_contents($request->getContent(true), 262145)) > 262144) {
            throw new ToolFailure('request_too_large', 413);
        }
        $catalog = new Catalog($caller, $config, $this->discovery, $this->resolver);
        $catalog->assistant?->protect(substr($request->headers->get('Authorization', ''), 7));

        return match ($request->attributes->get('_route')) {
            'mcp' => $this->mcp->respond($request, $catalog),
            'spec' => $this->specification($request, $catalog),
            'direct', 'gateway' => $this->execute(
                $request,
                $catalog,
                $operation ?? throw new ToolFailure('not_found', 404)
            ),
            default => throw new ToolFailure('not_found', 404),
        };
    }

    /** Reject unknown modes before a full view can trigger upstream requests. */
    private function specification(Request $request, Catalog $catalog): JsonResponse
    {
        $mode = $request->query->all()['mode'] ?? 'full';
        if (!in_array($mode, ['full', 'compact'], true)) {
            throw new ToolFailure('invalid_openapi_mode');
        }

        return new JsonResponse(OpenApi::document($catalog, compact: 'compact' === $mode));
    }

    /** The selected operation supplies its own JSON Schema at runtime. */
    private function execute(Request $request, Catalog $catalog, string $operation): Response
    {
        if ('json' !== $request->getContentTypeFormat()) {
            throw new ToolFailure('expected_json', 415);
        }
        $body = $request->getContent();
        try {
            $input = json_decode($body, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ToolFailure('invalid_json');
        }
        if (!$input instanceof \stdClass) {
            throw new ToolFailure('expected_object');
        }
        if ('direct' === $request->attributes->get('_route')) {
            $input = (object) ['tool' => $operation, 'arguments' => $input];
            $operation = 'call';
        }

        return new JsonResponse($this->gateway->run($catalog, $operation, (array) $input));
    }
}
