<?php

declare(strict_types=1);

use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineConnectionCheckStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Last connection test result per channel and environment (R9 S8, ADR-0018 D4/D6). TestConnection (config/services.php)
 * receives the store and writes after every test.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.connection_check_store', DoctrineConnectionCheckStore::class)
        ->args([service('doctrine.dbal.default_connection')]);
    $services->alias(ConnectionCheckStore::class, 'polkurier_sylius.connection_check_store');
};
