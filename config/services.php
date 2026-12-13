<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\RemoteAccountBooks;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationAvailability;
use Polkurier\SyliusPlugin\Application\Cancellation\AcknowledgeRemoteCancellation;
use Polkurier\SyliusPlugin\Application\Cancellation\CancelledOrderTracking;
use Polkurier\SyliusPlugin\Application\Cancellation\CancelShipment;
use Polkurier\SyliusPlugin\Application\Cancellation\CheckCancellation;
use Polkurier\SyliusPlugin\Application\Cancellation\ResolveCancellation;
use Polkurier\SyliusPlugin\Application\Carrier\ActiveAccountServices;
use Polkurier\SyliusPlugin\Application\Carrier\CarrierCatalogSnapshots;
use Polkurier\SyliusPlugin\Application\Carrier\ChannelCarrierCatalogs;
use Polkurier\SyliusPlugin\Application\Carrier\MappableServices;
use Polkurier\SyliusPlugin\Application\Carrier\MappingStatuses;
use Polkurier\SyliusPlugin\Application\Carrier\RefreshCarrierCatalog;
use Polkurier\SyliusPlugin\Application\Connection\TestConnection;
use Polkurier\SyliusPlugin\Application\Draft\CompareDraftServices;
use Polkurier\SyliusPlugin\Application\Draft\DiscardShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\OfferedDraftServices;
use Polkurier\SyliusPlugin\Application\Draft\OverrideRecipientPoint;
use Polkurier\SyliusPlugin\Application\Draft\PrepareShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\QuoteShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\RecipientPointRule;
use Polkurier\SyliusPlugin\Application\Draft\RestoreDraftSection;
use Polkurier\SyliusPlugin\Application\Draft\SaveShipmentDraft;
use Polkurier\SyliusPlugin\Application\Label\FetchLabel;
use Polkurier\SyliusPlugin\Application\Pickup\AvailablePickupWindows;
use Polkurier\SyliusPlugin\Application\Pickup\ChoosePickupWindow;
use Polkurier\SyliusPlugin\Application\Pickup\FetchPickupWindows;
use Polkurier\SyliusPlugin\Application\Pickup\PickupWindowCache;
use Polkurier\SyliusPlugin\Application\PickupPoint\MapTokens;
use Polkurier\SyliusPlugin\Application\PickupPoint\PickupPointLookups;
use Polkurier\SyliusPlugin\Application\Port\ActiveServiceCatalog;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerificationStore;
use Polkurier\SyliusPlugin\Application\Port\CarrierCatalog;
use Polkurier\SyliusPlugin\Application\Port\CheckoutClientLimiter;
use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Application\Port\ConnectionTester;
use Polkurier\SyliusPlugin\Application\Port\CredentialGaps;
use Polkurier\SyliusPlugin\Application\Port\CustomerTrackingReader;
use Polkurier\SyliusPlugin\Application\Port\LabelProvider;
use Polkurier\SyliusPlugin\Application\Port\MapTokenIssuer;
use Polkurier\SyliusPlugin\Application\Port\OrderCancellation;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\OrderSubmission;
use Polkurier\SyliusPlugin\Application\Port\PickupPointDirectory;
use Polkurier\SyliusPlugin\Application\Port\PickupWindows;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEligibilityReader;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentRecipientPoints;
use Polkurier\SyliusPlugin\Application\Port\ShipmentStatusStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentTrackingWriter;
use Polkurier\SyliusPlugin\Application\Port\ShipmentWeights;
use Polkurier\SyliusPlugin\Application\Port\ShippingConfiguration;
use Polkurier\SyliusPlugin\Application\Port\ShopApiBudget;
use Polkurier\SyliusPlugin\Application\Port\SimulatedPickupPointCatalog;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailStore;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Polkurier\SyliusPlugin\Application\Port\Valuation;
use Polkurier\SyliusPlugin\Application\Sender\ConfirmSenderPoint;
use Polkurier\SyliusPlugin\Application\Sender\PointConfirmationScope;
use Polkurier\SyliusPlugin\Application\Status\RefreshShipmentStatus;
use Polkurier\SyliusPlugin\Application\Status\StatusPollingPolicy;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Application\Status\SyncDueShipmentStatuses;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipment;
use Polkurier\SyliusPlugin\Application\Submission\ReconcileShipment;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseEligibility;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseShipment;
use Polkurier\SyliusPlugin\Application\Submission\StartAdditionalOrder;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequestValidator;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddressSplitter;
use Polkurier\SyliusPlugin\Infrastructure\Encryption\SyliusTokenCipher;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettings;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Listener\ChannelSettingsChangeLogger;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineApiProfileProvider;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineCredentialGaps;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineCustomerTrackingReader;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentDraftStore;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentEligibilityReader;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentRecipientPoints;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentTrackingWriter;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentWeights;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShippingConfiguration;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineStatusSyncRunStore;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget\RateLimiterCheckoutClientLimiter;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget\RateLimiterShopApiBudget;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\ApiUrlPolicy;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\AcknowledgeRemoteCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CancelShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChangeRecipientPointAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChannelProfileActionGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CheckCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChoosePickupWindowAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CompareDraftServicesAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmCancelShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmCreateShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmReleaseShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmResolveCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmSenderPointAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmStartAdditionalOrderAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CreateShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\DownloadShipmentLabelAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\FetchPickupWindowsAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\QuoteShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ReconcileShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RefreshCarrierCatalogAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RefreshShipmentStatusAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ReleaseShipmentAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ResetShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ResolveCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RestoreDraftSectionAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftPageAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentOrderPage;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShowShipmentOrderAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\StartAdditionalOrderAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\SyncShipmentTrackingAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\TestConnectionAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\UpdateShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftQuoter;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftSourceFactory;
use Polkurier\SyliusPlugin\Sylius\Admin\EventListener\ChannelDefaultListener;
use Polkurier\SyliusPlugin\Sylius\Admin\EventListener\CoverAddressDeleteGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\BankAccountType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ChannelSettingsType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\CodPaymentMethodType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\CoverAddressType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ParcelTemplateType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\SenderType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ShipmentDraftType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ShippingDefaultsType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ShippingMethodMappingType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\StoredApiProfileType;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\BankAccountGrid;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\ChannelSettingsGrid;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\CodPaymentMethodGrid;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\CoverAddressGrid;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\ParcelTemplateGrid;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\SenderGrid;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\ShippingDefaultsGrid;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\ShippingMethodMappingGrid;
use Polkurier\SyliusPlugin\Sylius\Admin\Menu\AdminMenuProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AcknowledgeRemoteCancellationPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CancellationCheckPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CancelShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CreateShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\DraftQuotePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\LabelFetchPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\MoneyFormatter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\PickupWindowsPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ProfileActionResultPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\RecipientPointChangePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ReconcileShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ReleaseShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ResolveCancellationPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceComparisonPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\StartAdditionalOrderPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\StatusRefreshPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRouteAccessListener;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\BankAccountExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\CarrierCatalogComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ChannelSettingsFormComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ConnectionTestComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ShipmentDraftPickupComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ShipmentDraftRecipientPointComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ShipmentDraftServiceComparisonComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\ConnectionCheckExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\ConnectionCheckRuntime;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\CredentialWarningRuntime;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\OrderPickupPointExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\OrderPickupPointRuntime;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\ShipmentDraftExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\ShipmentDraftRuntime;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\ShipmentSubmissionExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\ShipmentSubmissionRuntime;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\ShippingMethodMappingExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\ShippingMethodMappingRuntime;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\AllowedApiUrlValidator;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidBankAccountValidator;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidCoverAddressValidator;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidParcelTemplateValidator;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidSenderValidator;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidShippingDefaultsValidator;
use Polkurier\SyliusPlugin\Sylius\Console\SyncShipmentStatusesCommand;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\CartPickupPointSelector;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointRequirement;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PointMethodResolver;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PointsMapAssets;
use Polkurier\SyliusPlugin\Sylius\Shop\EventListener\CheckoutCompletionPickupPointListener;
use Polkurier\SyliusPlugin\Sylius\Shop\Form\Extension\SelectShippingTypeExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\CarrierLogoExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\CarrierLogoRuntime;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\Component\PickupPointComponent;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\OrderTrackingExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\OrderTrackingRuntime;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\PickupPointExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\PickupPointRuntime;
use Polkurier\SyliusPlugin\Sylius\Shop\Validator\PickupPointChosenValidator;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Sylius\Bundle\UiBundle\Twig\Component\ResourceFormComponent;
use Sylius\Component\Payment\Encryption\Encrypter;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

return static function (ContainerConfigurator $container, ContainerBuilder $builder) {
    $services = $container->services();
    $container->import('services/**');

    // Host allowlist for profile URLs; needed by the admin form under every transport, so a URL
    // stored while the mock transport is active cannot become an SSRF target after switching to http.
    $services->set('polkurier_sylius.api_url_policy', ApiUrlPolicy::class)
        ->args([
            param('polkurier_sylius.default_urls'),
            param('polkurier_sylius.additional_allowed_hosts'),
            param('polkurier_sylius.allow_insecure_http'),
        ]);

    // Own strict instance: independent of sylius_payment.encryption settings, never returns plain text.
    $services->set('polkurier_sylius.encrypter', Encrypter::class)
        ->args([param('polkurier_sylius.encryption.key_path'), true]);

    $services->set('polkurier_sylius.token_cipher', SyliusTokenCipher::class)
        ->args([service('polkurier_sylius.encrypter')]);
    $services->alias(TokenCipher::class, 'polkurier_sylius.token_cipher');

    $services->set('polkurier_sylius.api_profile_provider', DoctrineApiProfileProvider::class)
        ->args([
            service('polkurier_sylius.repository.channel_settings'),
            service('polkurier_sylius.token_cipher'),
        ]);
    $services->alias(ApiProfileProvider::class, 'polkurier_sylius.api_profile_provider');

    // ConnectionTester is aliased by the transport file (mock or http) loaded after this one.
    $services->set('polkurier_sylius.test_connection', TestConnection::class)
        ->args([
            service(ApiProfileProvider::class),
            service(ConnectionTester::class),
            service('logger'),
            service(ConnectionCheckStore::class),
            service(ClockInterface::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(TestConnection::class, 'polkurier_sylius.test_connection');

    $services->set('polkurier_sylius.channel_settings_change_logger', ChannelSettingsChangeLogger::class)
        ->args([service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier'])
        ->tag('doctrine.orm.entity_listener', ['entity' => ChannelSettings::class, 'event' => 'prePersist'])
        ->tag('doctrine.orm.entity_listener', ['entity' => ChannelSettings::class, 'event' => 'postUpdate']);

    // Services delivering to a recipient pickup point and their map provider (ADR-0008, decision 4).
    $services->set('polkurier_sylius.point_service_registry', PointServiceRegistry::class)
        ->args([param('polkurier_sylius.additional_point_services')]);
    $services->alias(PointServiceRegistry::class, 'polkurier_sylius.point_service_registry');

    // Carrier list snapshots per account; the only caller of CarrierCatalog (ADR-0008, decisions 6 and 7).
    $services->set('polkurier_sylius.carrier_catalog_snapshots', CarrierCatalogSnapshots::class)
        ->args([
            service(CarrierCatalog::class),
            service($builder->getParameter('polkurier_sylius.carrier_catalog.cache_pool')),
            service(ClockInterface::class),
            param('polkurier_sylius.transport'),
            param('polkurier_sylius.carrier_catalog.stale_after'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CarrierCatalogSnapshots::class, 'polkurier_sylius.carrier_catalog_snapshots');

    $services->set('polkurier_sylius.refresh_carrier_catalog', RefreshCarrierCatalog::class)
        ->args([
            service(ApiProfileProvider::class),
            service(CarrierCatalogSnapshots::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(RefreshCarrierCatalog::class, 'polkurier_sylius.refresh_carrier_catalog');

    // Stored snapshots of both accounts of a channel, read once per request (ADR-0008, decision 6).
    $services->set('polkurier_sylius.channel_carrier_catalogs', ChannelCarrierCatalogs::class)
        ->args([
            service(ApiProfileProvider::class),
            service(CarrierCatalogSnapshots::class),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(ChannelCarrierCatalogs::class, 'polkurier_sylius.channel_carrier_catalogs');

    // Carrier list entry of a service on the channel's active account, for the shipment draft rules
    // (ADR-0011 P8); reads snapshots only, active environment memoised per channel and request.
    $services->set('polkurier_sylius.active_account_services', ActiveAccountServices::class)
        ->args([
            service(ApiProfileProvider::class),
            service(ChannelCarrierCatalogs::class),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(ActiveServiceCatalog::class, 'polkurier_sylius.active_account_services');

    // Pickup point and courier services a shipping method may be mapped to; reads snapshots only
    // (ADR-0008, decisions 4 and 8; ADR-0011 P8).
    $services->set('polkurier_sylius.mappable_services', MappableServices::class)
        ->args([
            service(ChannelCarrierCatalogs::class),
            service(PointServiceRegistry::class),
        ]);
    $services->alias(MappableServices::class, 'polkurier_sylius.mappable_services');

    // Per-account service statuses and snapshot summaries; snapshots only (ADR-0008, decision 9).
    $services->set('polkurier_sylius.mapping_statuses', MappingStatuses::class)
        ->args([
            service(ChannelCarrierCatalogs::class),
            service(PointServiceRegistry::class),
        ]);
    $services->alias(MappingStatuses::class, 'polkurier_sylius.mapping_statuses');

    // Shop checkout pickup points (ADR-0009). Limiter state lives with the rate-limit guard's stores,
    // so every application server sees the same counters.
    $services->set('polkurier_sylius.checkout.limiter_storage', CacheStorage::class)
        ->args([service($builder->getParameter('polkurier_sylius.rate_limit.cache_pool'))]);

    $services->set('polkurier_sylius.checkout.shop_budget_limiter', RateLimiterFactory::class)
        ->args([
            [
                'id' => 'polkurier_sylius_shop_budget',
                'policy' => 'sliding_window',
                'limit' => param('polkurier_sylius.checkout.shop_budget'),
                'interval' => sprintf('%d seconds', $builder->getParameter('polkurier_sylius.rate_limit.interval')),
            ],
            service('polkurier_sylius.checkout.limiter_storage'),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
        ]);

    $services->set('polkurier_sylius.checkout.cart_attempts_limiter', RateLimiterFactory::class)
        ->args([
            [
                'id' => 'polkurier_sylius_cart_attempts',
                'policy' => 'sliding_window',
                'limit' => param('polkurier_sylius.checkout.cart_attempts.limit'),
                'interval' => sprintf('%d seconds', $builder->getParameter('polkurier_sylius.checkout.cart_attempts.interval')),
            ],
            service('polkurier_sylius.checkout.limiter_storage'),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
        ]);

    // API-bound checkout calls (cache misses) one client address may cause (security audit M-1).
    $services->set('polkurier_sylius.checkout.client_lookups_limiter', RateLimiterFactory::class)
        ->args([
            [
                'id' => 'polkurier_sylius_client_lookups',
                'policy' => 'sliding_window',
                'limit' => param('polkurier_sylius.checkout.client_lookups.limit'),
                'interval' => sprintf('%d seconds', $builder->getParameter('polkurier_sylius.checkout.client_lookups.interval')),
            ],
            service('polkurier_sylius.checkout.limiter_storage'),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
        ]);

    // Aggregate limit per IPv6 /56 next to the per-/64 one (R10 S3, SEC-01), same window as client_lookups.
    $services->set('polkurier_sylius.checkout.client_network_limiter', RateLimiterFactory::class)
        ->args([
            [
                'id' => 'polkurier_sylius_client_network',
                'policy' => 'sliding_window',
                'limit' => param('polkurier_sylius.checkout.client_lookups.network_limit'),
                'interval' => sprintf('%d seconds', $builder->getParameter('polkurier_sylius.checkout.client_lookups.interval')),
            ],
            service('polkurier_sylius.checkout.limiter_storage'),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
        ]);

    $services->set('polkurier_sylius.checkout.client_limiter', RateLimiterCheckoutClientLimiter::class)
        ->args([
            service('polkurier_sylius.checkout.client_lookups_limiter'),
            service('request_stack'),
            param('polkurier_sylius.transport'),
            service('polkurier_sylius.checkout.client_network_limiter'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CheckoutClientLimiter::class, 'polkurier_sylius.checkout.client_limiter');

    // Optional share of the shop budget per Polkurier account; no limiter at all when not configured.
    $accountBudget = $builder->getParameter('polkurier_sylius.checkout.account_budget');
    if (null !== $accountBudget) {
        $services->set('polkurier_sylius.checkout.account_budget_limiter', RateLimiterFactory::class)
            ->args([
                [
                    'id' => 'polkurier_sylius_account_budget',
                    'policy' => 'sliding_window',
                    'limit' => param('polkurier_sylius.checkout.account_budget'),
                    'interval' => sprintf('%d seconds', $builder->getParameter('polkurier_sylius.rate_limit.interval')),
                ],
                service('polkurier_sylius.checkout.limiter_storage'),
                service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            ]);
    }

    $services->set('polkurier_sylius.checkout.shop_api_budget', RateLimiterShopApiBudget::class)
        ->args([
            service('polkurier_sylius.checkout.shop_budget_limiter'),
            null === $accountBudget ? null : service('polkurier_sylius.checkout.account_budget_limiter'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ShopApiBudget::class, 'polkurier_sylius.checkout.shop_api_budget');

    // PickupPointDirectory and MapTokenIssuer are aliased by the transport file loaded after this one.
    $services->set('polkurier_sylius.pickup_point_lookups', PickupPointLookups::class)
        ->args([
            service(PickupPointDirectory::class),
            service(CheckoutClientLimiter::class),
            service(ShopApiBudget::class),
            service($builder->getParameter('polkurier_sylius.checkout.cache_pool')),
            param('polkurier_sylius.transport'),
            param('polkurier_sylius.checkout.negative_cache_ttl'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(PickupPointLookups::class, 'polkurier_sylius.pickup_point_lookups');

    $services->set('polkurier_sylius.map_tokens', MapTokens::class)
        ->args([
            service(MapTokenIssuer::class),
            service(CheckoutClientLimiter::class),
            service(ShopApiBudget::class),
            service($builder->getParameter('polkurier_sylius.checkout.cache_pool')),
            service(ClockInterface::class),
            param('polkurier_sylius.transport'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(MapTokens::class, 'polkurier_sylius.map_tokens');

    $services->set('polkurier_sylius.checkout.point_method_resolver', PointMethodResolver::class)
        ->args([
            service('polkurier_sylius.repository.shipping_method_mapping'),
            service(PointServiceRegistry::class),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(PointMethodResolver::class, 'polkurier_sylius.checkout.point_method_resolver');

    $services->set('polkurier_sylius.checkout.pickup_point_requirement', PickupPointRequirement::class)
        ->args([
            service(PointMethodResolver::class),
            service('polkurier_sylius.repository.shipment_pickup_point'),
            service(ApiProfileProvider::class),
            param('polkurier_sylius.transport'),
        ]);
    $services->alias(PickupPointRequirement::class, 'polkurier_sylius.checkout.pickup_point_requirement');

    $services->set('polkurier_sylius.checkout.cart_pickup_point_selector', CartPickupPointSelector::class)
        ->args([
            service(PointMethodResolver::class),
            service(PickupPointLookups::class),
            service(MapTokens::class),
            service(ApiProfileProvider::class),
            service('polkurier_sylius.repository.shipment_pickup_point'),
            service('polkurier_sylius.checkout.cart_attempts_limiter'),
            service(ClockInterface::class),
            param('polkurier_sylius.transport'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CartPickupPointSelector::class, 'polkurier_sylius.checkout.cart_pickup_point_selector');

    // Validation layers 1-3 and the completion safeguard share PickupPointRequirement (ADR-0009, decision 9).
    $services->set(PickupPointChosenValidator::class)
        ->args([
            service(PickupPointRequirement::class),
            service('sylius.repository.order'),
        ])
        ->tag('validator.constraint_validator');

    $services->set('polkurier_sylius.form.extension.checkout_select_shipping', SelectShippingTypeExtension::class)
        ->tag('form.type_extension');

    $services->set('polkurier_sylius.checkout.completion_pickup_point_listener', CheckoutCompletionPickupPointListener::class)
        ->args([
            service(PickupPointRequirement::class),
            service(PointMethodResolver::class),
            service('polkurier_sylius.repository.shipment_pickup_point'),
            service('polkurier_sylius.manager.shipment_pickup_point'),
            service('logger'),
        ])
        ->tag('kernel.event_listener', ['event' => 'workflow.sylius_order_checkout.transition.complete', 'method' => 'refuseCompletionWithoutPoint'])
        ->tag('kernel.event_listener', ['event' => 'workflow.sylius_order_checkout.completed.complete', 'method' => 'discardUnusedPoints'])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set('polkurier_sylius.twig.extension.pickup_point', PickupPointExtension::class)
        ->args([service(PointMethodResolver::class)])
        ->tag('twig.extension');

    // Valid point of each shipment on the checkout order summary: one points query per order (ADR-0009, decision 15).
    $services->set(PickupPointRuntime::class)
        ->args([service(PickupPointRequirement::class)])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Carrier logo next to each Polkurier-mapped method on the shipping step of channels that turn logos on in their
    // shipping defaults: one query per channel (ADR-0020).
    $services->set('polkurier_sylius.twig.extension.carrier_logo', CarrierLogoExtension::class)
        ->tag('twig.extension');

    $services->set(CarrierLogoRuntime::class)
        ->args([service('polkurier_sylius.repository.shipping_method_mapping')])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Shipment tracking block of the customer account order page in channels that turn it on in their shipping defaults:
    // one query per order, no API call (ADR-0025). The page itself is authorized by Sylius.
    $services->set('polkurier_sylius.customer_tracking_reader', DoctrineCustomerTrackingReader::class)
        ->args([service('doctrine.dbal.default_connection')]);
    $services->alias(CustomerTrackingReader::class, 'polkurier_sylius.customer_tracking_reader');

    $services->set('polkurier_sylius.twig.extension.order_tracking', OrderTrackingExtension::class)
        ->tag('twig.extension');

    $services->set(OrderTrackingRuntime::class)
        ->args([service(CustomerTrackingReader::class)])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set('polkurier_sylius.checkout.points_map_assets', PointsMapAssets::class)
        ->args([param('polkurier_sylius.points_map')]);

    // Point block of the shipping step; its action is the only place the shop asks the API (ADR-0009, decisions 4 and 5).
    $services->set('polkurier_sylius.twig.component.checkout.pickup_point', PickupPointComponent::class)
        ->args([
            service('sylius.context.cart'),
            service(PickupPointRequirement::class),
            service(CartPickupPointSelector::class),
            service('security.csrf.token_manager'),
            service('polkurier_sylius.checkout.points_map_assets'),
            service(LiveSessionRelease::class),
            service(SimulatedPickupPointCatalog::class)->nullOnInvalid(),
        ])
        ->call('setLiveResponder', [service('ux.live_component.live_responder')])
        ->tag('sylius.live_component.shop', [
            'key' => 'polkurier_sylius_shop:checkout:pickup_point',
            'template' => '@PolkurierSyliusPlugin/shop/checkout/component/pickup_point.html.twig',
        ]);

    // Admin panel (ADR-0007).
    $services->set(AllowedApiUrlValidator::class)
        ->args([service('polkurier_sylius.api_url_policy')])
        ->tag('validator.constraint_validator');

    $services->set(StoredApiProfileType::class)
        ->args([service(TokenCipher::class), service('translator')])
        ->tag('form.type');

    $services->set(ChannelSettingsType::class)
        ->args([service('translator'), param('polkurier_sylius.default_urls')])
        ->tag('form.type');

    // Live form: only the environment and the confirmation are models; tokens never (ADR-0010, decision 5).
    $services->set('polkurier_sylius.twig.component.channel_settings.form', ChannelSettingsFormComponent::class)
        ->args([
            service('polkurier_sylius.repository.channel_settings'),
            service('form.factory'),
            param('polkurier_sylius.model.channel_settings.class'),
            ChannelSettingsType::class,
        ])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:channel_settings:form',
            'template' => '@PolkurierSyliusPlugin/admin/channel_settings/form.html.twig',
        ]);

    $services->set(ChannelSettingsGrid::class)
        ->autoconfigure();

    // Shipping method mappings (ADR-0008, decision 11).
    $services->set(ShippingMethodMappingType::class)
        ->args([
            service(MappableServices::class),
            service('polkurier_sylius.repository.channel_settings'),
            param('polkurier_sylius.model.shipping_method_mapping.class'),
            param('sylius.model.shipping_method.class'),
        ])
        ->tag('form.type');

    // Live form: every change re-renders it, so the lists follow the chosen channel (ADR-0010, decision 2).
    // A re-render only submits the form to the component; it never flushes nor calls the API.
    $services->set('polkurier_sylius.twig.component.shipping_method_mapping.form', ResourceFormComponent::class)
        ->args([
            service('polkurier_sylius.repository.shipping_method_mapping'),
            service('form.factory'),
            param('polkurier_sylius.model.shipping_method_mapping.class'),
            ShippingMethodMappingType::class,
        ])
        ->tag('sylius.live_component.admin', ['key' => 'polkurier_sylius_admin:shipping_method_mapping:form']);

    $services->set(ShippingMethodMappingGrid::class)
        ->args([param('sylius.model.channel.class')])
        ->autoconfigure();

    // Per-channel senders and parcel templates (ADR-0011 D4, D5, decision 6).
    $services->set(ShipmentRequestValidator::class);

    $services->set(ValidSenderValidator::class)
        ->args([service(ShipmentRequestValidator::class)])
        ->tag('validator.constraint_validator');

    $services->set(ValidParcelTemplateValidator::class)
        ->args([service(ShipmentRequestValidator::class)])
        ->tag('validator.constraint_validator');

    $services->set(SenderType::class)
        ->args([param('sylius.model.channel.class'), param('polkurier_sylius.model.sender.class')])
        ->tag('form.type');

    $services->set(ParcelTemplateType::class)
        ->args([param('sylius.model.channel.class'), param('polkurier_sylius.model.parcel_template.class')])
        ->tag('form.type');

    $services->set('polkurier_sylius.twig.component.sender.form', ResourceFormComponent::class)
        ->args([
            service('polkurier_sylius.repository.sender'),
            service('form.factory'),
            param('polkurier_sylius.model.sender.class'),
            SenderType::class,
        ])
        ->tag('sylius.live_component.admin', ['key' => 'polkurier_sylius_admin:sender:form']);

    $services->set('polkurier_sylius.twig.component.parcel_template.form', ResourceFormComponent::class)
        ->args([
            service('polkurier_sylius.repository.parcel_template'),
            service('form.factory'),
            param('polkurier_sylius.model.parcel_template.class'),
            ParcelTemplateType::class,
        ])
        ->tag('sylius.live_component.admin', ['key' => 'polkurier_sylius_admin:parcel_template:form']);

    $services->set(SenderGrid::class)
        ->args([param('sylius.model.channel.class')])
        ->autoconfigure();

    $services->set(ParcelTemplateGrid::class)
        ->args([param('sylius.model.channel.class')])
        ->autoconfigure();

    // COD payout bank accounts per channel (ADR-0011 D6, D7; slice P7).
    $services->set(ValidBankAccountValidator::class)
        ->tag('validator.constraint_validator');

    $services->set(BankAccountType::class)
        ->args([param('sylius.model.channel.class'), param('polkurier_sylius.model.bank_account.class')])
        ->tag('form.type');

    $services->set('polkurier_sylius.twig.component.bank_account.form', ResourceFormComponent::class)
        ->args([
            service('polkurier_sylius.repository.bank_account'),
            service('form.factory'),
            param('polkurier_sylius.model.bank_account.class'),
            BankAccountType::class,
        ])
        ->tag('sylius.live_component.admin', ['key' => 'polkurier_sylius_admin:bank_account:form']);

    // The verification column is added only while Polkurier reports the verification as active for a configured
    // channel (ADR-0022 D4): the grid is built per request, so it reads the flag live, shared with the cells.
    $services->set(BankAccountGrid::class)
        ->args([
            param('sylius.model.channel.class'),
            service(VerificationAvailability::class),
            service('polkurier_sylius.repository.channel_settings'),
        ])
        ->autoconfigure();

    // The list reads the verification flag live per channel (one get_system_info per channel and request, shared with
    // the grid) and, only while it is on, the channel's Polkurier account book (one get_bank_accounts per channel and
    // request) for the status of each account (ADR-0022 D4, ADR-0021 W2).
    $services->set(BankAccountExtension::class)
        ->args([
            service(VerificationAvailability::class),
            service(RemoteAccountBooks::class),
            $builder->getParameter('polkurier_sylius.simulated'),
        ])
        ->tag('twig.extension')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Label address templates per channel (P11a): no default marker, so no ChannelDefaultListener; a template that is
    // the channel default cannot be deleted.
    $services->set(ValidCoverAddressValidator::class)
        ->tag('validator.constraint_validator');

    $services->set(CoverAddressType::class)
        ->args([param('sylius.model.channel.class'), param('polkurier_sylius.model.cover_address.class')])
        ->tag('form.type');

    $services->set('polkurier_sylius.twig.component.cover_address.form', ResourceFormComponent::class)
        ->args([
            service('polkurier_sylius.repository.cover_address'),
            service('form.factory'),
            param('polkurier_sylius.model.cover_address.class'),
            CoverAddressType::class,
        ])
        ->tag('sylius.live_component.admin', ['key' => 'polkurier_sylius_admin:cover_address:form']);

    $services->set(CoverAddressGrid::class)
        ->args([param('sylius.model.channel.class')])
        ->autoconfigure();

    $services->set(CoverAddressDeleteGuard::class)
        ->args([service('polkurier_sylius.repository.shipping_defaults')])
        ->tag('kernel.event_listener', ['event' => 'polkurier_sylius.cover_address.pre_delete', 'method' => 'onPreDelete']);

    // Channel shipping defaults: weight unit, description template, default insurance (ADR-0011 slice P9).
    $services->set(ValidShippingDefaultsValidator::class)
        ->tag('validator.constraint_validator');

    $services->set(ShippingDefaultsType::class)
        ->args([param('sylius.model.channel.class'), param('polkurier_sylius.model.shipping_defaults.class'), param('polkurier_sylius.model.cover_address.class')])
        ->tag('form.type');

    $services->set('polkurier_sylius.twig.component.shipping_defaults.form', ResourceFormComponent::class)
        ->args([
            service('polkurier_sylius.repository.shipping_defaults'),
            service('form.factory'),
            param('polkurier_sylius.model.shipping_defaults.class'),
            ShippingDefaultsType::class,
        ])
        ->tag('sylius.live_component.admin', ['key' => 'polkurier_sylius_admin:shipping_defaults:form']);

    $services->set(ShippingDefaultsGrid::class)
        ->args([param('sylius.model.channel.class')])
        ->autoconfigure();

    // Payment methods marked as cash on delivery per channel (ADR-0011 D6, slice P7).
    $services->set(CodPaymentMethodType::class)
        ->args([
            param('sylius.model.channel.class'),
            param('sylius.model.payment_method.class'),
            param('polkurier_sylius.model.cod_payment_method.class'),
            service('sylius.repository.channel'),
        ])
        ->tag('form.type');

    $services->set('polkurier_sylius.twig.component.cod_payment_method.form', ResourceFormComponent::class)
        ->args([
            service('polkurier_sylius.repository.cod_payment_method'),
            service('form.factory'),
            param('polkurier_sylius.model.cod_payment_method.class'),
            CodPaymentMethodType::class,
        ])
        ->tag('sylius.live_component.admin', ['key' => 'polkurier_sylius_admin:cod_payment_method:form']);

    $services->set(CodPaymentMethodGrid::class)
        ->args([param('sylius.model.channel.class')])
        ->autoconfigure();

    // Keeps exactly one default per channel; switches the default after the save, in one transaction.
    $listener = $services->set(ChannelDefaultListener::class)
        ->args([
            service('polkurier_sylius.repository.sender'),
            service('polkurier_sylius.repository.parcel_template'),
            service('polkurier_sylius.repository.bank_account'),
        ]);
    foreach (['sender', 'parcel_template', 'bank_account'] as $resource) {
        $listener
            ->tag('kernel.event_listener', ['event' => sprintf('polkurier_sylius.%s.pre_create', $resource), 'method' => 'onPreCreate'])
            ->tag('kernel.event_listener', ['event' => sprintf('polkurier_sylius.%s.pre_update', $resource), 'method' => 'onPreUpdate'])
            ->tag('kernel.event_listener', ['event' => sprintf('polkurier_sylius.%s.post_create', $resource), 'method' => 'onPostCreate'])
            ->tag('kernel.event_listener', ['event' => sprintf('polkurier_sylius.%s.post_update', $resource), 'method' => 'onPostUpdate'])
            ->tag('kernel.event_listener', ['event' => sprintf('polkurier_sylius.%s.post_delete', $resource), 'method' => 'onPostDelete']);
    }

    // SEC-5: role gate on every polkurier_sylius_admin_* route and (comprehensive audit SEC-04) every
    // polkurier_sylius_admin:* live component; priority 7 = after the router (32) and the firewall (8).
    $services->set(AdminRouteAccessListener::class)
        ->args([service('security.authorization_checker')])
        ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onKernelRequest', 'priority' => 7]);

    $services->set(ShippingMethodMappingExtension::class)
        ->tag('twig.extension');

    $services->set(ShippingMethodMappingRuntime::class)
        ->args([
            service('polkurier_sylius.repository.shipping_method_mapping'),
            service(MappingStatuses::class),
        ])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Credentials warning on the Sylius shipping method pages and the mapping grid (ADR-0008, change before R6):
    // one query per variant and request, reset between requests of a long-running worker.
    $services->set(CredentialWarningRuntime::class)
        ->args([service(CredentialGaps::class)])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Soft warning when switching a channel to production without a passed production test (R9 S8, ADR-0018 D4).
    $services->set(ConnectionCheckRuntime::class)
        ->args([service(ConnectionCheckStore::class)])
        ->tag('twig.runtime');
    $services->set(ConnectionCheckExtension::class)
        ->tag('twig.extension');

    // Pickup point on the admin order page: one query per order, never the API (ADR-0009, decision 15).
    $services->set(OrderPickupPointExtension::class)
        ->tag('twig.extension');

    $services->set(OrderPickupPointRuntime::class)
        ->args([service('polkurier_sylius.repository.shipment_pickup_point')])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set('polkurier_sylius.admin.menu_provider', AdminMenuProvider::class)
        ->tag('sylius_admin.main_menu_provider', ['priority' => -650]);

    $services->set(ChannelProfileActionGuard::class)
        ->args([
            service('polkurier_sylius.repository.channel_settings'),
            service('security.authorization_checker'),
            service('security.csrf.token_manager'),
        ]);

    // Message of the profile actions, shared by the POST fallback and the live cards (ADR-0010, decision 4).
    $services->set(ProfileActionResultPresenter::class)
        ->args([service('translator')]);

    $services->set(TestConnectionAction::class)
        ->args([
            service(ChannelProfileActionGuard::class),
            service(TestConnection::class),
            service('router'),
            service(ProfileActionResultPresenter::class),
            service(LiveSessionRelease::class),
        ])
        ->public()
        ->tag('controller.service_arguments');

    $services->set(RefreshCarrierCatalogAction::class)
        ->args([
            service(ChannelProfileActionGuard::class),
            service(RefreshCarrierCatalog::class),
            service('router'),
            service(ProfileActionResultPresenter::class),
            service(LiveSessionRelease::class),
        ])
        ->public()
        ->tag('controller.service_arguments');

    // Live cards of the channel settings; the API is called by their LiveAction only (ADR-0010, decision 3).
    $services->set('polkurier_sylius.twig.component.channel_settings.connection_test', ConnectionTestComponent::class)
        ->args([
            service(ChannelProfileActionGuard::class),
            service(TestConnection::class),
            service(ProfileActionResultPresenter::class),
            service('polkurier_sylius.repository.channel_settings'),
            service(ConnectionCheckStore::class),
            service(LiveSessionRelease::class),
        ])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:channel_settings:connection_test',
            'template' => '@PolkurierSyliusPlugin/admin/channel_settings/component/connection_test.html.twig',
        ]);

    $services->set('polkurier_sylius.twig.component.channel_settings.carrier_catalog', CarrierCatalogComponent::class)
        ->args([
            service(ChannelProfileActionGuard::class),
            service(RefreshCarrierCatalog::class),
            service(ChannelCarrierCatalogs::class),
            service(ProfileActionResultPresenter::class),
            service('polkurier_sylius.repository.channel_settings'),
            service(LiveSessionRelease::class),
        ])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:channel_settings:carrier_catalog',
            'template' => '@PolkurierSyliusPlugin/admin/channel_settings/component/carrier_catalog.html.twig',
        ]);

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
            service('doctrine.orm.entity_manager'),
            param('sylius.model.order_item_unit.class'),
        ]);
    $services->alias(ShipmentWeights::class, 'polkurier_sylius.shipment_weights');

    $services->set('polkurier_sylius.credential_gaps', DoctrineCredentialGaps::class)
        ->args([
            service('doctrine.orm.entity_manager'),
            param('polkurier_sylius.model.shipping_method_mapping.class'),
            param('polkurier_sylius.model.channel_settings.class'),
        ]);
    $services->alias(CredentialGaps::class, 'polkurier_sylius.credential_gaps');

    $services->set('polkurier_sylius.shipment_recipient_points', DoctrineShipmentRecipientPoints::class)
        ->args([
            service('doctrine.orm.entity_manager'),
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
        ->args([service('doctrine.dbal.default_connection')]);
    $services->alias(ShipmentDraftStore::class, 'polkurier_sylius.shipment_draft_store');

    // create_order attempts and the shipment row after `draft` (R6, ADR-0013).
    $services->set('polkurier_sylius.shipment_submission_store', DoctrineShipmentSubmissionStore::class)
        ->args([service('doctrine.dbal.default_connection')]);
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

    // Fresh Sylius order/shipment states for the re-check inside the create lock (SEC-2, L-7).
    $services->set('polkurier_sylius.shipment_eligibility_reader', DoctrineShipmentEligibilityReader::class)
        ->args([service('doctrine.dbal.default_connection')]);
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
            param('polkurier_sylius.order_submission.enabled'),
            param('polkurier_sylius.order_submission.application_id'),
            $builder->getParameter('polkurier_sylius.simulated'),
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
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ReconcileShipment::class, 'polkurier_sylius.reconcile_shipment');

    // Waybill into sylius_shipment.tracking (R6 S4, ADR-0013 D2, F1–F14): one conditional DBAL update.
    $services->set('polkurier_sylius.shipment_tracking_writer', DoctrineShipmentTrackingWriter::class)
        ->args([service('doctrine.dbal.default_connection')]);
    $services->alias(ShipmentTrackingWriter::class, 'polkurier_sylius.shipment_tracking_writer');

    $services->set('polkurier_sylius.sync_shipment_tracking', SyncShipmentTracking::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ShipmentTrackingWriter::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(SyncShipmentTracking::class, 'polkurier_sylius.sync_shipment_tracking');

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
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CheckCancellation::class, 'polkurier_sylius.check_cancellation');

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
            $builder->getParameter('polkurier_sylius.simulated'),
            param('polkurier_sylius.status_sync.enabled'),
            param('polkurier_sylius.status_sync.requests_per_minute'),
            param('polkurier_sylius.status_sync.batch_limit'),
            param('polkurier_sylius.status_sync.time_limit'),
            service(StatusSyncRunStore::class),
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
        ])
        ->tag('console.command');

    // Finished runs of the automatic checks and the "last run" line of the status card (R8 S6).
    $services->set('polkurier_sylius.status_sync_run_store', DoctrineStatusSyncRunStore::class)
        ->args([service('doctrine.dbal.default_connection')]);
    $services->alias(StatusSyncRunStore::class, 'polkurier_sylius.status_sync_run_store');

    $services->set(StatusSyncHealthCheck::class)
        ->args([
            service(StatusSyncRunStore::class),
            service(ClockInterface::class),
            service('logger'),
            param('polkurier_sylius.status_sync.enabled'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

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

    $services->set('polkurier_sylius.resolve_cancellation', ResolveCancellation::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ShipmentCancellationStore::class),
            service(CancelledOrderTracking::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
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
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(AcknowledgeRemoteCancellation::class, 'polkurier_sylius.acknowledge_remote_cancellation');

    // "Additional parcel" (ADR-0024): detaches the slot's created order, no API call; refused while submission is off (H14).
    $services->set('polkurier_sylius.start_additional_order', StartAdditionalOrder::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ShipmentEligibilityReader::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
            param('polkurier_sylius.order_submission.enabled'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(StartAdditionalOrder::class, 'polkurier_sylius.start_additional_order');

    // Page of one Polkurier order after an action on it: the draft page for the slot, its own page for a detached order (ADR-0024).
    $services->set(ShipmentOrderPage::class)
        ->args([service('router'), service(ShipmentSubmissionStore::class)]);

    $services->set(ShipmentDraftAccess::class)
        ->args([
            service('sylius.repository.shipment'),
            service('security.authorization_checker'),
            service('security.csrf.token_manager'),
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
            param('polkurier_sylius.model.sender.class'),
            service('doctrine'),
            param('polkurier_sylius.model.bank_account.class'),
            param('polkurier_sylius.model.cover_address.class'),
            param('polkurier_sylius.model.shipping_defaults.class'),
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
            param('polkurier_sylius.order_submission.enabled'),
            service(ShipmentCancellationStore::class),
            service(OfferedDraftServices::class),
            service(StatusSyncHealthCheck::class),
            service(BankAccountVerificationStore::class),
            service(VerificationAvailability::class),
            service(DetachedOrdersProvider::class),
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
            param('polkurier_sylius.order_submission.enabled'),
            param('polkurier_sylius.transport'),
            service(DetachedOrdersProvider::class),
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

    $services->set(ReleaseShipmentAction::class)
        ->args([
            service(ShipmentDraftAccess::class),
            service(ReleaseShipment::class),
            service(ReleaseShipmentPresenter::class),
            service('router'),
            service('security.token_storage'),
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
        ])
        ->tag('controller.service_arguments');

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
        ])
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
            service('security.authorization_checker'),
            service('security.csrf.token_manager'),
            service(ConfirmSenderPoint::class),
            service(PointConfirmationScope::class),
            service(ClockInterface::class),
            service('router'),
            service('translator'),
            service(LiveSessionRelease::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(ShipmentDraftExtension::class)
        ->tag('twig.extension');

    $services->set(ShipmentDraftRuntime::class)
        ->args([service(ShipmentDraftProvider::class)])
        ->tag('twig.runtime');

    $services->set(ShipmentSubmissionExtension::class)
        ->tag('twig.extension');

    $services->set(ShipmentSubmissionRuntime::class)
        ->args([
            service(ShipmentSubmissionStore::class),
            service(ClockInterface::class),
            service(DetachedOrdersProvider::class),
            service(StatusEmailStore::class),
        ])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);
};
