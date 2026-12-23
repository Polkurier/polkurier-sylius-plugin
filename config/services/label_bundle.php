<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Label\FetchLabelBundle;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\LabelBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Combined label of several created orders of one account (ADR-0028 K14-K16): the use case behind the bulk labels
 * action. LabelBundleProvider is aliased by the transport file (config/transport/*.php) to the label adapter.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.fetch_label_bundle', FetchLabelBundle::class)
        ->args([
            service(ApiProfileProvider::class),
            service(LabelBundleProvider::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentLabelStore::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            '$simulated' => $builder->getParameter('polkurier_sylius.simulated'),
            '$maxShipments' => param('polkurier_sylius.bulk.max_shipments'),
            '$groupSize' => param('polkurier_sylius.bulk.label_group_size'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(FetchLabelBundle::class, 'polkurier_sylius.fetch_label_bundle');
};
