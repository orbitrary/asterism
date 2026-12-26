<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Configuration\ConfigLoader;
use App\Discovery\Discovery;
use Psr\Container\ContainerInterface;

/** Publish a test catalog through the same discovery service as an administrator. */
final class ManualDiscovery
{
    /** The configured connection may supply a service credential. Personal tokens belong to calls only. */
    public static function publish(ContainerInterface $services, string $id): void
    {
        $config = $services->get(ConfigLoader::class)->load();
        $services->get(Discovery::class)->operations($config->connections[$id], refresh: true);
    }
}
