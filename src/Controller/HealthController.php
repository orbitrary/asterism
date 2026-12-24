<?php

declare(strict_types=1);

namespace App\Controller;

use App\Gateway\Readiness;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Local probes expose no configuration, identity or upstream details. */
final class HealthController
{
    /** Liveness does not depend on configuration or an upstream. */
    #[Route('/healthz', methods: ['GET'])]
    public function live(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok']);
    }

    /** Report configuration errors without disclosing their contents. */
    #[Route('/readyz', methods: ['GET'])]
    public function ready(Readiness $readiness): JsonResponse
    {
        if (null === $readiness->configuration()) {
            return new JsonResponse(['status' => 'unavailable'], 503);
        }

        return new JsonResponse(['status' => 'ready']);
    }
}
