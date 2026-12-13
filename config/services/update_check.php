<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\InstalledPluginVersion;
use Polkurier\SyliusPlugin\Application\Port\PluginReleaseSource;
use Polkurier\SyliusPlugin\Application\UpdateCheck\CheckPluginUpdate;
use Polkurier\SyliusPlugin\Application\UpdateCheck\UpdateCheckMemory;
use Polkurier\SyliusPlugin\Infrastructure\Composer\ComposerInstalledPluginVersion;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Plugin update check (ADR-0023): remembers the latest published release and compares it with the installed
 * version. The release source is bound per transport in config/transport/*.php (Packagist for http, none for mock).
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set(UpdateCheckMemory::class)
        ->args([
            service($builder->getParameter('polkurier_sylius.carrier_catalog.cache_pool')),
            service(ClockInterface::class),
            param('polkurier_sylius.transport'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set(ComposerInstalledPluginVersion::class);
    $services->alias(InstalledPluginVersion::class, ComposerInstalledPluginVersion::class);

    $services->set(CheckPluginUpdate::class)
        ->args([
            service(UpdateCheckMemory::class),
            service(PluginReleaseSource::class),
            service(InstalledPluginVersion::class),
            service(ClockInterface::class),
            param('polkurier_sylius.update_check.enabled'),
            service('logger'),
        ])
        ->private()
        ->tag('monolog.logger', ['channel' => 'polkurier']);
};
