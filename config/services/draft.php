<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Draft\CompareDraftServices;
use Polkurier\SyliusPlugin\Application\Draft\DiscardShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\OfferedDraftServices;
use Polkurier\SyliusPlugin\Application\Draft\PrepareShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\QuoteShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\RecipientPointRule;
use Polkurier\SyliusPlugin\Application\Draft\RestoreDraftSection;
use Polkurier\SyliusPlugin\Application\Draft\SaveShipmentDraft;
use Polkurier\SyliusPlugin\Application\Port\ActiveServiceCatalog;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\CredentialGaps;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentRecipientPoints;
use Polkurier\SyliusPlugin\Application\Port\ShipmentStatusStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentWeights;
use Polkurier\SyliusPlugin\Application\Port\ShippingConfiguration;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\Valuation;
use Polkurier\SyliusPlugin\Application\Sender\PointConfirmationScope;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequestValidator;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddressSplitter;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineCredentialGaps;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentDraftStore;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentRecipientPoints;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentWeights;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShippingConfiguration;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftSourceFactory;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Psr\Clock\ClockInterface;

/*
 * Shipment draft (ADR-0011 D2-D12, R5): configuration, weights, recipient point and credential readers, the draft preparation,
 * the stored draft edits and the shared submission store (also aliased as the cancellation, label and status store),
 * valuation and price comparison use cases.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // Shipment draft computed from the order (ADR-0011 D2, D5, D11, D12; R5 P4).
    $services->set('polkurier_sylius.shipping_configuration', DoctrineShippingConfiguration::class)
        ->args([
            service('polkurier_sylius.repository.sender'),
            service('polkurier_sylius.repository.parcel_template'),
            service('polkurier_sylius.repository.shipping_method_mapping'),
            service('polkurier_sylius.repository.cod_payment_method'),
            service('polkurier_sylius.repository.bank_account'),
            service('polkurier_sylius.repository.shipping_defaults'),
            service(PointConfirmationScope::class),
            service('polkurier_sylius.repository.cover_address'),
        ]);
    $services->alias(ShippingConfiguration::class, 'polkurier_sylius.shipping_configuration');

    $services->set('polkurier_sylius.shipment_weights', DoctrineShipmentWeights::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            param('sylius.model.order_item_unit.class'),
        ]);
    $services->alias(ShipmentWeights::class, 'polkurier_sylius.shipment_weights');

    $services->set('polkurier_sylius.credential_gaps', DoctrineCredentialGaps::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            '$mappingClass' => param('polkurier_sylius.model.shipping_method_mapping.class'),
            '$settingsClass' => param('polkurier_sylius.model.channel_settings.class'),
        ]);
    $services->alias(CredentialGaps::class, 'polkurier_sylius.credential_gaps');

    $services->set('polkurier_sylius.shipment_recipient_points', DoctrineShipmentRecipientPoints::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            param('polkurier_sylius.model.shipment_pickup_point.class'),
        ]);
    $services->alias(ShipmentRecipientPoints::class, 'polkurier_sylius.shipment_recipient_points');

    $services->set(StreetAddressSplitter::class);

    // Recipient point fit (R5 P11): a simulated point counts only on the mock transport.
    $services->set(RecipientPointRule::class)
        ->args([param('polkurier_sylius.transport')]);

    $services->set(PrepareShipmentDraft::class)
        ->args([
            service(ShippingConfiguration::class),
            service(ShipmentWeights::class),
            service(ShipmentRecipientPoints::class),
            service(StreetAddressSplitter::class),
            service(ShipmentRequestValidator::class),
            service(PointServiceRegistry::class),
            service(ActiveServiceCatalog::class),
            service(ClockInterface::class),
            service(RecipientPointRule::class),
        ]);

    // Live detached orders of a shipment per request (ADR-0024): the draft's COD and insurance rules count them.
    $services->set(DetachedOrdersProvider::class)
        ->args([service(ShipmentSubmissionStore::class)])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(ShipmentDraftSourceFactory::class)
        ->args([service(DetachedOrdersProvider::class)]);

    // Stored draft edits (ADR-0011 D3, "Model draftu"; R5 P6). Plain DBAL statements: a failed ORM
    // flush would close the EntityManager for the rest of the request.
    $services->set('polkurier_sylius.shipment_draft_store', DoctrineShipmentDraftStore::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(ShipmentDraftStore::class, 'polkurier_sylius.shipment_draft_store');

    // create_order attempts and the shipment row after `draft` (R6, ADR-0013).
    $services->set('polkurier_sylius.shipment_submission_store', DoctrineShipmentSubmissionStore::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(ShipmentSubmissionStore::class, 'polkurier_sylius.shipment_submission_store');
    // The same store records cancel_order attempts and the cancellation states (R6b).
    $services->alias(ShipmentCancellationStore::class, 'polkurier_sylius.shipment_submission_store');
    $services->alias(ShipmentLabelStore::class, 'polkurier_sylius.shipment_submission_store');
    $services->alias(ShipmentStatusStore::class, 'polkurier_sylius.shipment_submission_store');
    // Backlog of the automatic status checks for `polkurier:diagnose` (PERF-10), same filters as dueForStatusSync().
    $services->alias(StatusSyncBacklogReader::class, 'polkurier_sylius.shipment_submission_store');

    $services->set(SaveShipmentDraft::class)
        ->args([
            service(ShipmentDraftStore::class),
            service(ShippingConfiguration::class),
        ]);

    $services->set(DiscardShipmentDraft::class)
        ->args([service(ShipmentDraftStore::class)]);

    $services->set(RestoreDraftSection::class)
        ->args([service(ShipmentDraftStore::class)]);

    // Services the admin may choose on a draft: the active account's stored list only (ADR-0014 W6-D5).
    $services->set(OfferedDraftServices::class)
        ->args([service('polkurier_sylius.active_account_services'), service(PointServiceRegistry::class)]);

    $services->set(ShipmentDraftProvider::class)
        ->args([service(ShipmentDraftSourceFactory::class), service(PrepareShipmentDraft::class), service(ShipmentDraftStore::class)])
        ->tag('kernel.reset', ['method' => 'reset']);

    // Draft page, compact block on the order page and the explicit quote action (ADR-0011 decisions 5, 8, 9; R5 P5).
    $services->set('polkurier_sylius.quote_shipment_draft', QuoteShipmentDraft::class)
        ->args([
            service(ApiProfileProvider::class),
            service(Valuation::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(QuoteShipmentDraft::class, 'polkurier_sylius.quote_shipment_draft');

    // "Compare prices of all services" of the draft page (ADR-0014 W6c): one valuation, no stored result.
    $services->set('polkurier_sylius.compare_draft_services', CompareDraftServices::class)
        ->args([
            service(ApiProfileProvider::class),
            service(Valuation::class),
            service(OfferedDraftServices::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CompareDraftServices::class, 'polkurier_sylius.compare_draft_services');
};
