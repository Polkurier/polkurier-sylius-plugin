<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\OrderShipmentStatesReader;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineOrderShipmentStatesReader;

/*
 * Quick action on the Sylius admin order list (ADR-0026): the single-query reader of the Polkurier state of every
 * shipment on a page of orders. Database only, no API call.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.order_shipment_states_reader', DoctrineOrderShipmentStatesReader::class)
        ->args([service('doctrine.dbal.default_connection')]);
    $services->alias(OrderShipmentStatesReader::class, 'polkurier_sylius.order_shipment_states_reader');
};
