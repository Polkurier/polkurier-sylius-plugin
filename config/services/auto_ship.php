<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\AutoShip\ApplyShipRule;
use Polkurier\SyliusPlugin\Application\Port\AutoShipBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\AutoShipStore;
use Polkurier\SyliusPlugin\Application\Port\SyliusShipmentShipper;
use Polkurier\SyliusPlugin\Application\Tracking\ResolveTrackingWaybill;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineAutoShipStore;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AutoShipPresenter;
use Polkurier\SyliusPlugin\Sylius\Shipment\StateMachineShipmentShipper;
use Sylius\Bundle\CoreBundle\Mailer\ShipmentEmailManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Order state rules (ADR-0034): the automatic Sylius "ship" of shipments whose Polkurier order matches the channel's rule.
 * The store reads the due shipments and remembers unsuccessful attempts; the shipper applies `sylius_shipment.ship` through the Sylius state machine and sends
 * the Sylius shipment e-mail. The use case takes the per-shipment locks of the shared lock factory, like the other
 * shipment operations. Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.auto_ship_store', DoctrineAutoShipStore::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(AutoShipStore::class, 'polkurier_sylius.auto_ship_store');
    $services->alias(AutoShipBacklogReader::class, 'polkurier_sylius.auto_ship_store');

    $services->set('polkurier_sylius.sylius_shipment_shipper', StateMachineShipmentShipper::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            service('sylius.repository.shipment'),
            service('sylius_abstraction.state_machine'),
            service(ShipmentEmailManagerInterface::class),
            service(ResolveTrackingWaybill::class),
        ]);
    $services->alias(SyliusShipmentShipper::class, 'polkurier_sylius.sylius_shipment_shipper');

    $services->set('polkurier_sylius.apply_ship_rule', ApplyShipRule::class)
        ->args([
            service(AutoShipStore::class),
            service(SyliusShipmentShipper::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ApplyShipRule::class, 'polkurier_sylius.apply_ship_rule');

    // Flash after an admin action (create, reconcile, status refresh) that applied the rule.
    $services->set(AutoShipPresenter::class)
        ->args([service('translator')]);
};
