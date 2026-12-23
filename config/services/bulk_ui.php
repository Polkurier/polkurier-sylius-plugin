<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Bulk\BulkCreateShipments;
use Polkurier\SyliusPlugin\Application\Label\FetchLabelBundle;
use Polkurier\SyliusPlugin\Application\Label\FetchProtocolBundle;
use Polkurier\SyliusPlugin\Application\Label\ShipmentDocumentKind;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\BulkSelectionReader;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineBulkSelectionReader;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkLabelGroups;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkResultsMemory;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkReturnMemory;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkReviewBuilder;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkSelectionLoader;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkShipmentsAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\BulkCreateShipmentsAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\BulkShipmentsPageAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\DownloadDocumentBundleAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BulkCreatePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\LabelBundlePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRequestGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\BulkReturnExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\BulkReturnRuntime;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Bulk shipping admin UI (ADR-0028 W5, W6): the bulk page (GET, no API call), the "send selected" POST and the combined
 * label POST, with the constant-query selection loader, the review builder and the session memories of the last runs
 * and of the last selection (the way back from the draft pages).
 * The use cases behind the POSTs are registered in bulk_create.php and label_bundle.php.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.bulk_selection_reader', DoctrineBulkSelectionReader::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(BulkSelectionReader::class, 'polkurier_sylius.bulk_selection_reader');

    $services->set(BulkSelectionLoader::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            service(BulkSelectionReader::class),
            '$orderClass' => param('sylius.model.order.class'),
            '$shipmentClass' => param('sylius.model.shipment.class'),
            '$maxShipments' => param('polkurier_sylius.bulk.max_shipments'),
        ]);

    $services->set(BulkLabelGroups::class)
        ->args([
            service(ApiProfileProvider::class),
            '$simulated' => $builder->getParameter('polkurier_sylius.simulated'),
            '$maxShipments' => param('polkurier_sylius.bulk.max_shipments'),
            '$groupSize' => param('polkurier_sylius.bulk.label_group_size'),
        ]);

    $services->set(BulkReviewBuilder::class)
        ->args([
            service(ShipmentDraftProvider::class),
            service(ApiProfileProvider::class),
            service(BulkLabelGroups::class),
            '$transport' => param('polkurier_sylius.transport'),
            '$createEnabled' => param('polkurier_sylius.order_submission.enabled'),
        ]);

    $services->set(BulkResultsMemory::class)
        ->args([service('request_stack'), service(ClockInterface::class)]);

    $services->set(BulkReturnMemory::class)
        ->args([service('request_stack'), param('polkurier_sylius.bulk.max_shipments')]);

    $services->set(BulkReturnExtension::class)
        ->tag('twig.extension');

    $services->set(BulkReturnRuntime::class)
        ->args([service(BulkReturnMemory::class)])
        ->tag('twig.runtime');

    $services->set(BulkShipmentsAccess::class)
        ->args([service(AdminRequestGuard::class)]);

    $services->set(BulkCreatePresenter::class)
        ->args([service('translator')]);

    $services->set(LabelBundlePresenter::class)
        ->args([service('translator')]);

    $services->set(BulkShipmentsPageAction::class)
        ->args([
            service(BulkShipmentsAccess::class),
            service(BulkSelectionLoader::class),
            service(BulkReviewBuilder::class),
            service(BulkResultsMemory::class),
            service(BulkReturnMemory::class),
            service(BulkCreatePresenter::class),
            service('twig'),
            service(ClockInterface::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(BulkCreateShipmentsAction::class)
        ->args([
            service(BulkShipmentsAccess::class),
            service(BulkSelectionLoader::class),
            service(BulkReviewBuilder::class),
            service(ShipmentDraftProvider::class),
            service(DetachedOrdersProvider::class),
            service(BulkCreateShipments::class),
            service(BulkResultsMemory::class),
            service('router'),
            service('security.token_storage'),
            service(LiveSessionRelease::class),
            service('translator'),
            '$enabled' => param('polkurier_sylius.order_submission.enabled'),
            '$timeBudgetSeconds' => param('polkurier_sylius.bulk.time_budget'),
        ])
        ->tag('controller.service_arguments');

    // One action class per document kind (ADR-0028 K14, R7b-P2): the routes name these service ids.
    foreach ([
        'polkurier_sylius.admin.download_label_bundle' => [ShipmentDocumentKind::Label, FetchLabelBundle::class],
        'polkurier_sylius.admin.download_protocol_bundle' => [ShipmentDocumentKind::Protocol, FetchProtocolBundle::class],
    ] as $id => [$kind, $useCase]) {
        $services->set($id, DownloadDocumentBundleAction::class)
            ->args([
                $kind,
                service(BulkShipmentsAccess::class),
                service(BulkSelectionLoader::class),
                service($useCase),
                service(LabelBundlePresenter::class),
                service('router'),
                service('security.token_storage'),
                service(LiveSessionRelease::class),
                service(ClockInterface::class),
                param('polkurier_sylius.bulk.max_shipments'),
            ])
            ->tag('controller.service_arguments');
    }
};
