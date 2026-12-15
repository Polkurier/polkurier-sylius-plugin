<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Label\FetchLabel;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\LabelProvider;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\DownloadShipmentLabelAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentOrderPage;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\LabelFetchPresenter;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Label of a created Polkurier order (R7, ADR-0015): the fetch use case, its presenter and the download action.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.fetch_label', FetchLabel::class)
        ->args([
            service(ApiProfileProvider::class),
            service(LabelProvider::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentLabelStore::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            $builder->getParameter('polkurier_sylius.simulated'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(FetchLabel::class, 'polkurier_sylius.fetch_label');

    // Downloading the label of a created Polkurier order (R7 L3, ADR-0015).
    $services->set(LabelFetchPresenter::class)
        ->args([service('translator')]);

    $services->set(DownloadShipmentLabelAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(FetchLabel::class),
            service(LabelFetchPresenter::class),
            service(ShipmentOrderPage::class),
            service('security.token_storage'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');
};
