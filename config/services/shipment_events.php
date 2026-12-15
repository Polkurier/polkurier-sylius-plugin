<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Infrastructure\EventDispatcher\SymfonyShipmentEvents;

/*
 * Events of the Polkurier order lifecycle (audit ARCH-12, experimental extension point): the event dispatcher adapter of
 * the ShipmentEvents port. Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.shipment_events', SymfonyShipmentEvents::class)
        ->args([
            service('event_dispatcher'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ShipmentEvents::class, 'polkurier_sylius.shipment_events');
};
