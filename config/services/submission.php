<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\AutoShip\ApplyShipRule;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\OrderSubmission;
use Polkurier\SyliusPlugin\Application\Port\PickupWindows;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEligibilityReader;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentTrackingWriter;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipment;
use Polkurier\SyliusPlugin\Application\Submission\ReconcileShipment;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseEligibility;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseShipment;
use Polkurier\SyliusPlugin\Application\Tracking\ResolveTrackingWaybill;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentEligibilityReader;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentTrackingWriter;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmCreateShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmReleaseShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CreateShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ReconcileShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ReleaseShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentOrderPage;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\SyncShipmentTrackingAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\EventListener\ShipTrackingListener;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AutoShipPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CreateShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ReconcileShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ReleaseShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Creating a Polkurier order from a draft (R6, ADR-0013): eligibility re-check, create, reconcile, release, waybill copy to Sylius,
 * and the admin actions and presenters in front of them.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    // Fresh Sylius order/shipment states for the re-check inside the create lock (SEC-2, L-7).
    $services->set('polkurier_sylius.shipment_eligibility_reader', DoctrineShipmentEligibilityReader::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(ShipmentEligibilityReader::class, 'polkurier_sylius.shipment_eligibility_reader');

    // Explicit admin "create shipment" action (R6 S2, ADR-0013): the only guard of order_submission.enabled.
    $services->set('polkurier_sylius.create_shipment', CreateShipment::class)
        ->args([
            service(ApiProfileProvider::class),
            service(OrderSubmission::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentEligibilityReader::class),
            service(PickupWindows::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            '$enabled' => param('polkurier_sylius.order_submission.enabled'),
            '$applicationId' => param('polkurier_sylius.order_submission.application_id'),
            '$simulated' => $builder->getParameter('polkurier_sylius.simulated'),
            '$events' => service(ShipmentEvents::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CreateShipment::class, 'polkurier_sylius.create_shipment');

    // Release of an `unknown` attempt (R6 S3, D16, E5–E7): verified by a recent clean check or declared by the admin.
    $services->set(ReleaseEligibility::class)
        ->args([$builder->getParameter('polkurier_sylius.simulated') ? 0 : 300]);

    $services->set('polkurier_sylius.release_shipment', ReleaseShipment::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ReleaseEligibility::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ReleaseShipment::class, 'polkurier_sylius.release_shipment');

    // Reconciliation of an `unknown` attempt through get_orders (R6 S3, ADR-0013 D3, E1–E12).
    $services->set('polkurier_sylius.reconcile_shipment', ReconcileShipment::class)
        ->args([
            service(ApiProfileProvider::class),
            service(OrderQuery::class),
            service(ShipmentSubmissionStore::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            $builder->getParameter('polkurier_sylius.simulated'),
            service(ShipmentEvents::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ReconcileShipment::class, 'polkurier_sylius.reconcile_shipment');

    // Waybill into sylius_shipment.tracking (R6 S4, ADR-0013 D2, F1–F14): one conditional DBAL update.
    $services->set('polkurier_sylius.shipment_tracking_writer', DoctrineShipmentTrackingWriter::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(ShipmentTrackingWriter::class, 'polkurier_sylius.shipment_tracking_writer');

    $services->set('polkurier_sylius.sync_shipment_tracking', SyncShipmentTracking::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ShipmentTrackingWriter::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            service(ShipmentCancellationStore::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(SyncShipmentTracking::class, 'polkurier_sylius.sync_shipment_tracking');

    // Empty tracking at the Sylius `ship` transition (R6c, ADR-0013 F10): set on the entity, joins the Sylius flush.
    $services->set('polkurier_sylius.resolve_tracking_waybill', ResolveTrackingWaybill::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ClockInterface::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ResolveTrackingWaybill::class, 'polkurier_sylius.resolve_tracking_waybill');

    $services->set('polkurier_sylius.ship_tracking_listener', ShipTrackingListener::class)
        ->args([service(ResolveTrackingWaybill::class)])
        ->tag('kernel.event_listener', ['event' => 'sylius.shipment.pre_ship', 'method' => 'onPreShip'])
        ->tag('kernel.event_listener', ['event' => 'workflow.sylius_shipment.transition.ship', 'method' => 'onTransition']);

    $services->set(CreateShipmentPresenter::class)
        ->args([service('translator')]);

    // Confirmation page (GET, no API call) and the create action (POST) of R6 S2 (ADR-0013, D13).
    $services->set(ConfirmCreateShipmentAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentDraftProvider::class),
            service(ApiProfileProvider::class),
            service('twig'),
            service('router'),
            service('translator'),
            '$enabled' => param('polkurier_sylius.order_submission.enabled'),
            '$transport' => param('polkurier_sylius.transport'),
            '$detachedOrders' => service(DetachedOrdersProvider::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(CreateShipmentAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftProvider::class),
            service(CreateShipment::class),
            service(CreateShipmentPresenter::class),
            service('router'),
            service('security.token_storage'),
            service(SyncShipmentTracking::class),
            service(TrackingSyncPresenter::class),
            service(LiveSessionRelease::class),
            service(ApplyShipRule::class),
            service(AutoShipPresenter::class),
        ])
        ->tag('controller.service_arguments');

    // Reconcile (POST) and release (GET confirmation without API call, POST) of R6 S3.
    $services->set(ReconcileShipmentPresenter::class)
        ->args([service('translator')]);

    $services->set(ReconcileShipmentAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ReconcileShipment::class),
            service(ReconcileShipmentPresenter::class),
            service('router'),
            service('security.token_storage'),
            service(SyncShipmentTracking::class),
            service(TrackingSyncPresenter::class),
            service(LiveSessionRelease::class),
            service(ApplyShipRule::class),
            service(AutoShipPresenter::class),
        ])
        ->tag('controller.service_arguments');

    // Manual "copy the waybill to Sylius" (R6 S4, F5).
    $services->set(TrackingSyncPresenter::class)
        ->args([service('translator')]);

    $services->set(SyncShipmentTrackingAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(SyncShipmentTracking::class),
            service(TrackingSyncPresenter::class),
            service(ShipmentOrderPage::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(ReleaseShipmentPresenter::class)
        ->args([service('translator')]);

    $services->set(ConfirmReleaseShipmentAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentSubmissionStore::class),
            service(ReleaseEligibility::class),
            service(ClockInterface::class),
            service('twig'),
            service('router'),
            service('translator'),
        ])
        ->tag('controller.service_arguments');

    $services->set(ReleaseShipmentAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ReleaseShipment::class),
            service(ReleaseShipmentPresenter::class),
            service('router'),
            service('security.token_storage'),
        ])
        ->tag('controller.service_arguments');
};
