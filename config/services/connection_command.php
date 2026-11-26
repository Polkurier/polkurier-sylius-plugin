<?php

declare(strict_types=1);

use Polkurier\SyliusPlugin\Application\Connection\TestConnection;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Sylius\Console\TestConnectionCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

// Console twin of the admin "test connection" action (R9 S7); same use case, no extra logic.
return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(TestConnectionCommand::class)
        ->args([service(TestConnection::class), service(ApiProfileProvider::class), service('sylius.repository.channel')])
        ->tag('console.command');
};
