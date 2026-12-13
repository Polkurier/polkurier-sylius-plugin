<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\RetentionStore;
use Polkurier\SyliusPlugin\Application\Retention\PurgeRetainedData;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineRetentionStore;
use Polkurier\SyliusPlugin\Sylius\Console\PurgeRetentionCommand;
use Symfony\Component\Clock\ClockInterface;

/*
 * Data retention `polkurier:retention:purge` (R10 S6, ADR-0019 D7): the store, the use case and the command.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.retention_store', DoctrineRetentionStore::class)
        ->args([service('doctrine.dbal.default_connection')]);
    $services->alias(RetentionStore::class, 'polkurier_sylius.retention_store');

    $services->set(PurgeRetainedData::class)
        ->args([
            service(RetentionStore::class),
            service(ClockInterface::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set(PurgeRetentionCommand::class)
        ->args([service(PurgeRetainedData::class)])
        ->tag('console.command');
};
