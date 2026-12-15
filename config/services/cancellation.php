<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Cancellation\AcknowledgeRemoteCancellation;
use Polkurier\SyliusPlugin\Application\Cancellation\CancelledOrderTracking;
use Polkurier\SyliusPlugin\Application\Cancellation\CancelShipment;
use Polkurier\SyliusPlugin\Application\Cancellation\CheckCancellation;
use Polkurier\SyliusPlugin\Application\Cancellation\ResolveCancellation;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\OrderCancellation;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentTrackingWriter;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\AcknowledgeRemoteCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CancelShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CheckCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmCancelShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmResolveCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ResolveCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentOrderPage;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AcknowledgeRemoteCancellationPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CancellationCheckPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CancelShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ResolveCancellationPresenter;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Cancelling a created Polkurier order, checking and resolving an unknown cancellation (R6b, ADR-0013): use cases,
 * admin actions and presenters.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    // Cancellation of a created Polkurier order (R6b, ADR-0013 "Decyzje R6b").
    $services->set('polkurier_sylius.cancelled_order_tracking', CancelledOrderTracking::class)
        ->args([service(ShipmentTrackingWriter::class), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CancelledOrderTracking::class, 'polkurier_sylius.cancelled_order_tracking');

    $services->set('polkurier_sylius.cancel_shipment', CancelShipment::class)
        ->args([
            service(ApiProfileProvider::class),
            service(OrderCancellation::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentCancellationStore::class),
            service(CancelledOrderTracking::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            $builder->getParameter('polkurier_sylius.simulated'),
            service(ShipmentEvents::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CancelShipment::class, 'polkurier_sylius.cancel_shipment');

    $services->set('polkurier_sylius.check_cancellation', CheckCancellation::class)
        ->args([
            service(ApiProfileProvider::class),
            service(OrderQuery::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentCancellationStore::class),
            service(CancelledOrderTracking::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            $builder->getParameter('polkurier_sylius.simulated'),
            service(ShipmentEvents::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CheckCancellation::class, 'polkurier_sylius.check_cancellation');

    $services->set('polkurier_sylius.resolve_cancellation', ResolveCancellation::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ShipmentCancellationStore::class),
            service(CancelledOrderTracking::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            service(ShipmentEvents::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ResolveCancellation::class, 'polkurier_sylius.resolve_cancellation');

    $services->set('polkurier_sylius.acknowledge_remote_cancellation', AcknowledgeRemoteCancellation::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ShipmentCancellationStore::class),
            service(CancelledOrderTracking::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            service(ShipmentEvents::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(AcknowledgeRemoteCancellation::class, 'polkurier_sylius.acknowledge_remote_cancellation');

    // Confirmation pages (GET, no API call) of cancelling a Polkurier order and of resolving an unknown
    // cancellation (R6b, ADR-0013 "Decyzje R6b").
    $services->set(ConfirmCancelShipmentAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentSubmissionStore::class),
            service(ClockInterface::class),
            service('twig'),
            service('router'),
            service('translator'),
        ])
        ->tag('controller.service_arguments');

    $services->set(ConfirmResolveCancellationAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentSubmissionStore::class),
            service(ClockInterface::class),
            service('twig'),
            service('router'),
            service('translator'),
        ])
        ->tag('controller.service_arguments');

    // Cancelling a created Polkurier order, checking an unknown cancellation and resolving it by hand (R6b).
    $services->set(CancelShipmentPresenter::class)
        ->args([service('translator')]);

    $services->set(CancellationCheckPresenter::class)
        ->args([service('translator')]);

    $services->set(ResolveCancellationPresenter::class)
        ->args([service('translator')]);

    $services->set(AcknowledgeRemoteCancellationPresenter::class)
        ->args([service('translator')]);

    $services->set(CancelShipmentAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(CancelShipment::class),
            service(CancelShipmentPresenter::class),
            service(ShipmentOrderPage::class),
            service('security.token_storage'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(CheckCancellationAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(CheckCancellation::class),
            service(CancellationCheckPresenter::class),
            service(ShipmentOrderPage::class),
            service('security.token_storage'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(ResolveCancellationAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ResolveCancellation::class),
            service(ResolveCancellationPresenter::class),
            service(ShipmentOrderPage::class),
            service('security.token_storage'),
            service('translator'),
        ])
        ->tag('controller.service_arguments');

    $services->set(AcknowledgeRemoteCancellationAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(AcknowledgeRemoteCancellation::class),
            service(AcknowledgeRemoteCancellationPresenter::class),
            service(ShipmentOrderPage::class),
            service('security.token_storage'),
        ])
        ->tag('controller.service_arguments');
};
