<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\ConnectionTester;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockConnectionTester;
use Psr\Clock\ClockInterface;

/*
 * Transport "mock" (default): every port answers locally and flags its results as simulated.
 * No HTTP client, SDK facade or rate-limit guard is registered.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.connection_tester.mock', MockConnectionTester::class)
        ->args([service(ClockInterface::class)]);

    $services->alias(ConnectionTester::class, 'polkurier_sylius.connection_tester.mock');
};
