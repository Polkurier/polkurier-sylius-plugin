<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Label\FetchProtocol;
use Polkurier\SyliusPlugin\Application\Label\FetchProtocolBundle;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\ProtocolBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\ProtocolProvider;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\DownloadShipmentProtocolAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentOrderPage;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\LabelFetchPresenter;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Handover protocol of a created Polkurier order (R7b, ADR-0033): the fetch use case and the download action, and the
 * combined protocol of the bulk page (R7b-P2), whose action lives with the other bulk actions (services/bulk_ui.php).
 * The presenter is shared with the label (services/label.php). Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.fetch_protocol', FetchProtocol::class)
        ->args([
            service(ApiProfileProvider::class),
            service(ProtocolProvider::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentLabelStore::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            $builder->getParameter('polkurier_sylius.simulated'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(FetchProtocol::class, 'polkurier_sylius.fetch_protocol');

    $services->set('polkurier_sylius.fetch_protocol_bundle', FetchProtocolBundle::class)
        ->args([
            service(ApiProfileProvider::class),
            service(ProtocolBundleProvider::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentLabelStore::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            '$simulated' => $builder->getParameter('polkurier_sylius.simulated'),
            '$maxShipments' => param('polkurier_sylius.bulk.max_shipments'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(FetchProtocolBundle::class, 'polkurier_sylius.fetch_protocol_bundle');

    $services->set(DownloadShipmentProtocolAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(FetchProtocol::class),
            service(LabelFetchPresenter::class),
            service(ShipmentOrderPage::class),
            service('security.token_storage'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');
};
