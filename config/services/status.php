<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\AutoShip\ApplyShipRule;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentStatusStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Polkurier\SyliusPlugin\Application\Status\RefreshShipmentStatus;
use Polkurier\SyliusPlugin\Application\Status\StatusPollingPolicy;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Application\Status\SyncDueShipmentStatuses;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineStatusSyncRunStore;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RefreshShipmentStatusAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentOrderPage;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AutoShipPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\StatusRefreshPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Polkurier\SyliusPlugin\Sylius\Console\SyncShipmentStatusesCommand;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Status of created Polkurier orders (R8, ADR-0016): polling policy, manual refresh, the automatic run and its command,
 * run history and health check, and the manual refresh action.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    // Status of created Polkurier orders (R8, ADR-0016): manual refresh and the automatic run (S5).
    $services->set(StatusPollingPolicy::class);

    $services->set('polkurier_sylius.refresh_shipment_status', RefreshShipmentStatus::class)
        ->args([
            service(ApiProfileProvider::class),
            service(OrderQuery::class),
            service(ShipmentSubmissionStore::class),
            service(ShipmentStatusStore::class),
            service(StatusPollingPolicy::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            $builder->getParameter('polkurier_sylius.simulated'),
            service(ShipmentEvents::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(RefreshShipmentStatus::class, 'polkurier_sylius.refresh_shipment_status');

    $services->set('polkurier_sylius.sync_due_shipment_statuses', SyncDueShipmentStatuses::class)
        ->args([
            service(ShipmentStatusStore::class),
            service('polkurier_sylius.refresh_shipment_status'),
            service(SyncShipmentTracking::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(SymfonyClockInterface::class),
            service('logger'),
            '$simulated' => $builder->getParameter('polkurier_sylius.simulated'),
            '$enabled' => param('polkurier_sylius.status_sync.enabled'),
            '$requestsPerMinute' => param('polkurier_sylius.status_sync.requests_per_minute'),
            '$batchLimit' => param('polkurier_sylius.status_sync.batch_limit'),
            '$timeLimitSeconds' => param('polkurier_sylius.status_sync.time_limit'),
            '$runs' => service(StatusSyncRunStore::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(SyncDueShipmentStatuses::class, 'polkurier_sylius.sync_due_shipment_statuses');

    $services->set(SyncShipmentStatusesCommand::class)
        // The guard exists on the http transport only; on mock there is nothing to inspect.
        ->args([
            service(SyncDueShipmentStatuses::class),
            service('polkurier_sylius.api_guard')->nullOnInvalid(),
            // ADR-0027: the customer status e-mails run after the checks.
            service('polkurier_sylius.send_due_status_emails'),
            // ADR-0034: the order state rules run after the checks, before the e-mails.
            service(ApplyShipRule::class),
        ])
        ->tag('console.command');

    // Finished runs of the automatic checks and the "last run" line of the status card (R8 S6).
    $services->set('polkurier_sylius.status_sync_run_store', DoctrineStatusSyncRunStore::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(StatusSyncRunStore::class, 'polkurier_sylius.status_sync_run_store');

    $services->set(StatusSyncHealthCheck::class)
        ->args([
            service(StatusSyncRunStore::class),
            service(ClockInterface::class),
            service('logger'),
            param('polkurier_sylius.status_sync.enabled'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    // Manual refresh of the status of a created Polkurier order (R8 S3, ADR-0016 Q5).
    $services->set(StatusRefreshPresenter::class)
        ->args([service('translator')]);

    $services->set(RefreshShipmentStatusAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(RefreshShipmentStatus::class),
            service(StatusRefreshPresenter::class),
            service(ShipmentOrderPage::class),
            service('security.token_storage'),
            service(SyncShipmentTracking::class),
            service(TrackingSyncPresenter::class),
            service(LiveSessionRelease::class),
            service(ApplyShipRule::class),
            service(AutoShipPresenter::class),
        ])
        ->tag('controller.service_arguments');
};
