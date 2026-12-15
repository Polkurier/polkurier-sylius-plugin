<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\ShipmentEligibilityReader;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\StartAdditionalOrder;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmStartAdditionalOrderAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShowShipmentOrderAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\StartAdditionalOrderAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\StartAdditionalOrderPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Additional parcel (ADR-0024): detaching the created order of a draft slot, its confirmation page and the detached order page.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    // "Additional parcel" (ADR-0024): detaches the slot's created order, no API call; refused while submission is off (H14).
    $services->set('polkurier_sylius.start_additional_order', StartAdditionalOrder::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ShipmentEligibilityReader::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            param('polkurier_sylius.order_submission.enabled'),
            service(ShipmentEvents::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(StartAdditionalOrder::class, 'polkurier_sylius.start_additional_order');

    // Additional parcel (ADR-0024 S3): confirmation page (GET, no API call), the detach action (POST) and the page of a
    // detached order.
    $services->set(StartAdditionalOrderPresenter::class)
        ->args([service('translator')]);

    $services->set(ConfirmStartAdditionalOrderAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentSubmissionStore::class),
            service(DetachedOrdersProvider::class),
            service(ClockInterface::class),
            service('twig'),
            service('router'),
            service('translator'),
            param('polkurier_sylius.order_submission.enabled'),
        ])
        ->tag('controller.service_arguments');

    $services->set(StartAdditionalOrderAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(StartAdditionalOrder::class),
            service(StartAdditionalOrderPresenter::class),
            service('router'),
            service('security.token_storage'),
        ])
        ->tag('controller.service_arguments');

    $services->set(ShowShipmentOrderAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentDraftPageRenderer::class),
            service('router'),
        ])
        ->tag('controller.service_arguments');
};
