<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Configuration\ConfigLoader;
use App\Credentials\Resolver;
use App\Discovery\Discovery;
use Psr\Container\ContainerInterface;

/** Publish a synthetic listing through the same credential resolver and storage as a manual import. */
final class ManualDiscovery
{
    public static function publish(ContainerInterface $services, string $id, string $user = 'alex'): void
    {
        $config = $services->get(ConfigLoader::class)->load();
        $caller = $config->principal($user);
        $service = $services->get(Resolver::class)->resolve($config->connections[$id], $caller, $config->security);
        $services->get(Discovery::class)->operations($service, $caller, refresh: true);
    }
}
