<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\InvalidConfiguration;
use App\Storage\StorageFailure;

/** Share one local check between the public page and the readiness probe. */
final readonly class Readiness
{
    public function __construct(private ConfigLoader $config)
    {
    }

    /** Read the current configuration without contacting any upstream or exposing errors. */
    public function configuration(): ?GatewayConfig
    {
        try {
            return $this->config->load();
        } catch (InvalidConfiguration | StorageFailure) {
            return null;
        }
    }
}
