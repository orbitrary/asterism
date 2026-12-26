<?php

declare(strict_types=1);

namespace App\Controller;

use App\Account\Accounts;
use App\Admin\Administration;
use App\Admin\ExchangeFiles;
use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Storage\StorageFailure;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Administrative keys only. Neither browser cookies, MCP tokens nor ordinary keys grant this capability. */
final readonly class AdminApiController
{
    public function __construct(
        private Accounts $accounts,
        private Administration $admin,
        private ConfigLoader $config,
        #[Target('gateway')] private RateLimiterFactoryInterface $limiter,
    ) {
    }

    /** Use bounded JSON bodies even for read actions to keep identity filters out of URLs. */
    #[Route('/api/admin/{action}', name: 'admin_api', methods: ['POST'], requirements: ['action' => '[a-z.]+'])]
    public function __invoke(#[\SensitiveParameter] Request $request, string $action): JsonResponse
    {
        try {
            $response = $this->dispatch($request, $action);
        } catch (\DomainException $error) {
            $code = $error->getMessage();
            $response = new JsonResponse(['error' => $code], 'conflict' === $code ? 409 : 422);
        } catch (StorageFailure | \PDOException | InvalidConfiguration) {
            $response = new JsonResponse(['error' => 'unavailable'], 503);
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** Check authentication before decoding input or returning configuration errors. */
    private function dispatch(Request $request, string $action): JsonResponse
    {
        if (!$this->limiter->create($request->getClientIp())->consume()->isAccepted()) {
            return new JsonResponse(['error' => 'throttled'], 429);
        }
        $actor = $this->accounts->bearer($request->headers->get('Authorization', ''), true);
        if (!$actor || !$request->isSecure()) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }
        $origin = $this->config->load()->security->origin;
        if ($origin && $request->getSchemeAndHttpHost() !== $origin) {
            return new JsonResponse(['error' => 'access_denied'], 403);
        }
        if ('json' !== $request->getContentTypeFormat()) {
            return new JsonResponse(['error' => 'expected_json'], 415);
        }
        $raw = stream_get_contents($request->getContent(true), ExchangeFiles::MAX_BYTES + 1);
        $data = ExchangeFiles::decode($raw, true);

        $response = new JsonResponse();
        $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_PRESERVE_ZERO_FRACTION);

        return $response->setData($this->admin->run($action, $data, $actor->principal()));
    }
}
