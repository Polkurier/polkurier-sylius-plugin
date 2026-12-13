<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Bulk\BulkCreateShipments;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipment;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Bulk shipping (ADR-0028 W1): the use case that sends many shipments through the unchanged CreateShipment, one after
 * another, under the global run lock and the time budget `polkurier_sylius.bulk.time_budget`.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.bulk_create_shipments', BulkCreateShipments::class)
        ->args([
            service(CreateShipment::class),
            service(SyncShipmentTracking::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            param('polkurier_sylius.bulk.time_budget'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(BulkCreateShipments::class, 'polkurier_sylius.bulk_create_shipments');
};
