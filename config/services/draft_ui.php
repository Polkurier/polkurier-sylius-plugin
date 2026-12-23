<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationAvailability;
use Polkurier\SyliusPlugin\Application\Draft\CompareDraftServices;
use Polkurier\SyliusPlugin\Application\Draft\DiscardShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\OfferedDraftServices;
use Polkurier\SyliusPlugin\Application\Draft\OpenRecipientPointMap;
use Polkurier\SyliusPlugin\Application\PickupPoint\OpenAdminPointsMap;
use Polkurier\SyliusPlugin\Application\Draft\OverrideRecipientPoint;
use Polkurier\SyliusPlugin\Application\Draft\QuoteShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\RecipientPointRule;
use Polkurier\SyliusPlugin\Application\Draft\RestoreDraftSection;
use Polkurier\SyliusPlugin\Application\Draft\SaveShipmentDraft;
use Polkurier\SyliusPlugin\Application\Pickup\AvailablePickupWindows;
use Polkurier\SyliusPlugin\Application\Pickup\ChoosePickupWindow;
use Polkurier\SyliusPlugin\Application\Pickup\FetchPickupWindows;
use Polkurier\SyliusPlugin\Application\Pickup\PickupWindowCache;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerificationStore;
use Polkurier\SyliusPlugin\Application\Port\PickupWindows;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\SimulatedPickupPointCatalog;
use Polkurier\SyliusPlugin\Application\Sender\ConfirmSenderPoint;
use Polkurier\SyliusPlugin\Application\Sender\PointConfirmationScope;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChangeRecipientPointAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChoosePickupWindowAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CompareDraftServicesAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmSenderPointAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\SenderPointPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\AdminPointsMapExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\AdminPointsMapRuntime;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\SenderPointComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\FetchPickupWindowsAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\QuoteShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ResetShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RestoreDraftSectionAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftPageAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentOrderPage;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\UpdateShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftQuoter;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftSourceFactory;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ShipmentDraftType;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\DraftQuotePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\MoneyFormatter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\PickupWindowsPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\RecipientPointChangePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceComparisonPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRequestGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ShipmentDraftParcelsComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ShipmentDraftPickupComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ShipmentDraftRecipientPointComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ShipmentDraftServiceComparisonComponent;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Admin shipment draft page (ADR-0011, ADR-0014): page renderer and actions, live cards, courier pickup windows,
 * recipient and sender point actions, price comparison, and the session release.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    // Page of one Polkurier order after an action on it: the draft page for the slot, its own page for a detached order (ADR-0024).
    $services->set(ShipmentOrderPage::class)
        ->args([service('router'), service(ShipmentSubmissionStore::class)]);

    $services->set(ShipmentDraftAccess::class)
        ->args([
            service('sylius.repository.shipment'),
            service(AdminRequestGuard::class),
            service(ShipmentSubmissionStore::class),
        ]);

    $services->set(MoneyFormatter::class)
        ->args([service('translator')]);

    $services->set(DraftQuotePresenter::class)
        ->args([service('translator'), service(MoneyFormatter::class)]);

    $services->set(ServiceComparisonPresenter::class)
        ->args([service('translator'), service(MoneyFormatter::class)]);

    $services->set(ShipmentDraftType::class)
        ->args([
            '$senderClass' => param('polkurier_sylius.model.sender.class'),
            '$doctrine' => service('doctrine'),
            '$bankAccountClass' => param('polkurier_sylius.model.bank_account.class'),
            '$coverAddressClass' => param('polkurier_sylius.model.cover_address.class'),
            '$shippingDefaultsClass' => param('polkurier_sylius.model.shipping_defaults.class'),
        ])
        ->tag('form.type');

    $services->set(ShipmentDraftPageRenderer::class)
        ->args([
            service(ShipmentDraftProvider::class),
            service('form.factory'),
            service('twig'),
            service(ShipmentSubmissionStore::class),
            service(ClockInterface::class),
            service(AvailablePickupWindows::class),
            '$createEnabled' => param('polkurier_sylius.order_submission.enabled'),
            '$cancellations' => service(ShipmentCancellationStore::class),
            '$offeredServices' => service(OfferedDraftServices::class),
            '$statusSyncHealth' => service(StatusSyncHealthCheck::class),
            '$bankAccountVerifications' => service(BankAccountVerificationStore::class),
            '$verificationAvailability' => service(VerificationAvailability::class),
            '$detachedOrders' => service(DetachedOrdersProvider::class),
            '$pointsMapEnabled' => param('polkurier_sylius.admin_points_map.enabled'),
        ]);

    $services->set(ShipmentDraftPageAction::class)
        ->args([service(ShipmentDraftAccess::class), service(ShipmentDraftPageRenderer::class)])
        ->tag('controller.service_arguments');

    $services->set(UpdateShipmentDraftAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service('form.factory'),
            service(ShipmentDraftSourceFactory::class),
            service(SaveShipmentDraft::class),
            service(ShipmentDraftProvider::class),
            service(ShipmentDraftPageRenderer::class),
            service('router'),
            service('translator'),
            service(ShipmentDraftQuoter::class),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(ResetShipmentDraftAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(DiscardShipmentDraft::class),
            service(ShipmentDraftProvider::class),
            service('router'),
            service('translator'),
        ])
        ->tag('controller.service_arguments');

    $services->set(RestoreDraftSectionAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(RestoreDraftSection::class),
            service(ShipmentDraftProvider::class),
            service('router'),
            service('translator'),
        ])
        ->tag('controller.service_arguments');

    $services->set(ShipmentDraftQuoter::class)
        ->args([
            service(ShipmentDraftProvider::class),
            service(QuoteShipmentDraft::class),
            service(DraftQuotePresenter::class),
        ]);

    $services->set(CompareDraftServicesAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftProvider::class),
            service(CompareDraftServices::class),
            service(ServiceComparisonPresenter::class),
            service(ShipmentDraftPageRenderer::class),
            service('router'),
            service('translator'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(QuoteShipmentDraftAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftQuoter::class),
            service('router'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    // Courier pickup of the draft (ADR-0011 "Realizacja P10", ADR-0014 W7a): windows are fetched by the explicit POST
    // action or by the pickup live card's actions, and kept per account and query for 30 minutes in the carrier
    // catalog pool; rendering the draft page reads that cache only.
    $services->set(PickupWindowCache::class)
        ->args([
            service($builder->getParameter('polkurier_sylius.carrier_catalog.cache_pool')),
            param('polkurier_sylius.transport'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set('polkurier_sylius.fetch_pickup_windows', FetchPickupWindows::class)
        ->args([
            service(ApiProfileProvider::class),
            service(PickupWindows::class),
            service(PickupWindowCache::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(FetchPickupWindows::class, 'polkurier_sylius.fetch_pickup_windows');

    $services->set(AvailablePickupWindows::class)
        ->args([service(ApiProfileProvider::class), service(PickupWindowCache::class), param('polkurier_sylius.pickup_windows.auto_fetch'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set(ChoosePickupWindow::class)
        ->args([service(ShipmentDraftStore::class), service(AvailablePickupWindows::class)]);

    $services->set(PickupWindowsPresenter::class)
        ->args([service('translator')]);

    $services->set(FetchPickupWindowsAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftProvider::class),
            service(FetchPickupWindows::class),
            service(PickupWindowsPresenter::class),
            service('router'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    // Closes the admin or customer session before a live action or an admin POST action calls the API (ADR-0014
    // W7b-D5, ADR-0009, ADR-0019 PERF-07).
    $services->set(LiveSessionRelease::class)
        ->args([service('request_stack')]);

    // Live pickup card of the draft (ADR-0014 W7a): fetches the windows once by itself when none are cached; the API
    // is called by its LiveActions only, after the same administrator and CSRF checks as FetchPickupWindowsAction.
    $services->set('polkurier_sylius.twig.component.shipment_draft.pickup', ShipmentDraftPickupComponent::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftProvider::class),
            service(AvailablePickupWindows::class),
            service(FetchPickupWindows::class),
            service(PickupWindowsPresenter::class),
            service(LiveSessionRelease::class),
        ])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:shipment_draft:pickup',
            'template' => '@PolkurierSyliusPlugin/admin/shipment_draft/component/pickup.html.twig',
        ]);

    // Live parcel rows of the draft (ADR-0014 W7e): the add and remove buttons re-render the rows only; the actions check
    // the administrator role and read, store and send nothing. The main form's `parcel_rows` POST stays the fallback.
    $services->set('polkurier_sylius.twig.component.shipment_draft.parcels', ShipmentDraftParcelsComponent::class)
        ->args([
            service('form.factory'),
            service(AdminRequestGuard::class),
            service('translator'),
        ])
        ->call('setLiveResponder', [service('ux.live_component.live_responder')])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:shipment_draft:parcels',
            'template' => '@PolkurierSyliusPlugin/admin/shipment_draft/component/parcels.html.twig',
        ]);

    // Live "compare prices" card of the draft (ADR-0014 W6d): the API is called by its LiveAction only, after the same
    // administrator and CSRF checks as CompareDraftServicesAction, which stays the fallback without JavaScript.
    $services->set('polkurier_sylius.twig.component.shipment_draft.service_comparison', ShipmentDraftServiceComparisonComponent::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftProvider::class),
            service(CompareDraftServices::class),
            service(ServiceComparisonPresenter::class),
            service(ShipmentDraftQuoter::class),
            service(LiveSessionRelease::class),
        ])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:shipment_draft:service_comparison',
            'template' => '@PolkurierSyliusPlugin/admin/shipment_draft/component/service_comparison.html.twig',
        ]);

    $services->set(ChoosePickupWindowAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftProvider::class),
            service(ChoosePickupWindow::class),
            service('router'),
            service('translator'),
        ])
        ->tag('controller.service_arguments');

    // Recipient point of the draft (R5 P11): an explicit admin action; confirms the point with the admin
    // pickup point directory (admin timeouts, no shop budget) aliased by the transport file.
    $services->set(OverrideRecipientPoint::class)
        ->args([
            service(ShipmentDraftStore::class),
            service(ApiProfileProvider::class),
            service('polkurier_sylius.pickup_point_directory.admin'),
            service(PointServiceRegistry::class),
            service(RecipientPointRule::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set(RecipientPointChangePresenter::class)
        ->args([service('translator')]);

    // Points map of the draft's recipient point (ADR-0012 P3): the admin instance of MapTokens shares the checkout's cached
    // token and pause, without the checkout's client limiter and shop budget.
    // Shared with the sender's drop-off point card (ADR-0037).
    $services->set(OpenAdminPointsMap::class)
        ->args([
            service(ApiProfileProvider::class),
            service('polkurier_sylius.map_tokens.admin'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set(OpenRecipientPointMap::class)
        ->args([
            service(OpenAdminPointsMap::class),
            service(PointServiceRegistry::class),
        ]);

    // Live "pickup point" card of the draft (ADR-0014 W7c): the API is called by its LiveAction only, after the same
    // role and CSRF checks as ChangeRecipientPointAction; a saved point reloads the page.
    $services->set('polkurier_sylius.twig.component.shipment_draft.recipient_point', ShipmentDraftRecipientPointComponent::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftProvider::class),
            service(OverrideRecipientPoint::class),
            service(RecipientPointChangePresenter::class),
            service(LiveSessionRelease::class),
            service('request_stack'),
            service('router'),
            service(OpenRecipientPointMap::class),
            service('polkurier_sylius.checkout.points_map_assets'),
            service(SimulatedPickupPointCatalog::class)->nullOnInvalid(),
            '$mapEnabled' => param('polkurier_sylius.admin_points_map.enabled'),
        ])
        ->call('setLiveResponder', [service('ux.live_component.live_responder')])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:shipment_draft:recipient_point',
            'template' => '@PolkurierSyliusPlugin/admin/shipment_draft/component/recipient_point.html.twig',
        ]);

    $services->set(ChangeRecipientPointAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ShipmentDraftProvider::class),
            service(OverrideRecipientPoint::class),
            service('router'),
            service(RecipientPointChangePresenter::class),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    // Sender drop-off point confirmation (R5 P10): an explicit admin action; uses the admin pickup point
    // directory (admin timeouts, no shop budget) aliased by the transport file.
    $services->set(PointConfirmationScope::class)
        ->args([service(ApiProfileProvider::class), param('polkurier_sylius.transport')]);

    $services->set('polkurier_sylius.confirm_sender_point', ConfirmSenderPoint::class)
        ->args([
            service(ApiProfileProvider::class),
            service('polkurier_sylius.pickup_point_directory.admin'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ConfirmSenderPoint::class, 'polkurier_sylius.confirm_sender_point');

    $services->set(ConfirmSenderPointAction::class)
        ->args([
            service('polkurier_sylius.repository.sender'),
            service(AdminRequestGuard::class),
            service(ConfirmSenderPoint::class),
            service(PointConfirmationScope::class),
            service(ClockInterface::class),
            service('router'),
            service('translator'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    // Drop-off point card of the sender edit page (ADR-0037): the map shares the admin map core and token pause with
    // the draft's recipient card; the chosen point is confirmed by ConfirmSenderPoint before it is stored.
    $services->set(SenderPointPresenter::class)
        ->args([service('translator')]);

    $services->set('polkurier_sylius.twig.component.sender.point', SenderPointComponent::class)
        ->args([
            service(AdminRequestGuard::class),
            service('polkurier_sylius.repository.sender'),
            service(ConfirmSenderPoint::class),
            service(PointConfirmationScope::class),
            service(ClockInterface::class),
            service(OpenAdminPointsMap::class),
            service('polkurier_sylius.checkout.points_map_assets'),
            service(PointServiceRegistry::class),
            service(SimulatedPickupPointCatalog::class)->nullOnInvalid(),
            service(SenderPointPresenter::class),
            service(LiveSessionRelease::class),
            service('request_stack'),
            service('router'),
            '$mapEnabled' => param('polkurier_sylius.admin_points_map.enabled'),
        ])
        ->call('setLiveResponder', [service('ux.live_component.live_responder')])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:sender:point',
            'template' => '@PolkurierSyliusPlugin/admin/sender/component/point.html.twig',
        ]);

    // The sender page loads the map driver only with the admin map on (audit SEC-22, ADR-0037 N2).
    $services->set(AdminPointsMapExtension::class)
        ->tag('twig.extension');

    $services->set(AdminPointsMapRuntime::class)
        ->args(['$enabled' => param('polkurier_sylius.admin_points_map.enabled')])
        ->tag('twig.runtime');
};
