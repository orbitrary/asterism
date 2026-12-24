<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    // Discover the site's own catalogues when Symfony builds the container.
    $locales = ['en'];
    foreach (glob(dirname(__DIR__, 2) . '/translations/messages.*.yaml') ?: [] as $file) {
        if (preg_match('/^messages\.([a-z]{2,3}(?:_[A-Z]{2})?)\.yaml$/D', basename($file), $matches)) {
            $locales[] = $matches[1];
        }
    }

    $container->extension('framework', [
        'default_locale' => 'en',
        'enabled_locales' => array_values(array_unique($locales)),
        'translator' => ['fallbacks' => ['en']],
    ]);
};
