<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\RemoteAccountBooks;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationAvailability;
use Polkurier\SyliusPlugin\Application\Carrier\ActiveAccountServices;
use Polkurier\SyliusPlugin\Application\Carrier\CarrierCatalogSnapshots;
use Polkurier\SyliusPlugin\Application\Carrier\ChannelCarrierCatalogs;
use Polkurier\SyliusPlugin\Application\Carrier\MappableServices;
use Polkurier\SyliusPlugin\Application\Carrier\MappingStatuses;
use Polkurier\SyliusPlugin\Application\Carrier\RefreshCarrierCatalog;
use Polkurier\SyliusPlugin\Application\Connection\TestConnection;
use Polkurier\SyliusPlugin\Application\Port\ActiveServiceCatalog;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\CarrierCatalog;
use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Application\Port\ConnectionTester;
use Polkurier\SyliusPlugin\Application\Port\CredentialGaps;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailStore;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequestValidator;
use Polkurier\SyliusPlugin\Infrastructure\Encryption\SyliusTokenCipher;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettings;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Listener\ChannelSettingsChangeLogger;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineApiProfileProvider;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\ApiUrlPolicy;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChannelProfileActionGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RefreshCarrierCatalogAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\TestConnectionAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\EventListener\ChannelDefaultListener;
use Polkurier\SyliusPlugin\Sylius\Admin\EventListener\CoverAddressDeleteGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\BankAccountType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ChannelSettingsType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\CodPaymentMethodType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\CoverAddressType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ParcelTemplateType;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\SenderType;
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
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ProfileActionResultPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRequestGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRouteAccessListener;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\BankAccountExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\CarrierCatalogComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ChannelSettingsFormComponent;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\ConnectionTestComponent;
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
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Sylius\Bundle\UiBundle\Twig\Component\ResourceFormComponent;
use Sylius\Component\Payment\Encryption\Encrypter;
use Symfony\Component\DependencyInjection\ContainerBuilder;

return static function (ContainerConfigurator $container, ContainerBuilder $builder) {
    $services = $container->services();
    $container->import('services/**');

    // Host allowlist for profile URLs; needed by the admin form under every transport, so a URL
    // stored while the mock transport is active cannot become an SSRF target after switching to http.
    $services->set('polkurier_sylius.api_url_policy', ApiUrlPolicy::class)
        ->args([
            '$defaultUrls' => param('polkurier_sylius.default_urls'),
            '$additionalAllowedHosts' => param('polkurier_sylius.additional_allowed_hosts'),
            '$allowInsecureHttp' => param('polkurier_sylius.allow_insecure_http'),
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
            '$transport' => param('polkurier_sylius.transport'),
            '$staleAfterSeconds' => param('polkurier_sylius.carrier_catalog.stale_after'),
            '$logger' => service('logger'),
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
            '$resourceClass' => param('polkurier_sylius.model.channel_settings.class'),
            '$formClass' => ChannelSettingsType::class,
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
            '$mappingClass' => param('polkurier_sylius.model.shipping_method_mapping.class'),
            '$shippingMethodClass' => param('sylius.model.shipping_method.class'),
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
        ->args(['$channelClass' => param('sylius.model.channel.class'), '$senderClass' => param('polkurier_sylius.model.sender.class')])
        ->tag('form.type');

    $services->set(ParcelTemplateType::class)
        ->args(['$channelClass' => param('sylius.model.channel.class'), '$parcelTemplateClass' => param('polkurier_sylius.model.parcel_template.class')])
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
        ->args(['$channelClass' => param('sylius.model.channel.class'), '$bankAccountClass' => param('polkurier_sylius.model.bank_account.class')])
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
            service(LiveSessionRelease::class),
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
            service(LiveSessionRelease::class),
        ])
        ->tag('twig.extension')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Label address templates per channel (P11a): no default marker, so no ChannelDefaultListener; a template that is
    // the channel default cannot be deleted.
    $services->set(ValidCoverAddressValidator::class)
        ->tag('validator.constraint_validator');

    $services->set(CoverAddressType::class)
        ->args(['$channelClass' => param('sylius.model.channel.class'), '$coverAddressClass' => param('polkurier_sylius.model.cover_address.class')])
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
        ->args(['$channelClass' => param('sylius.model.channel.class'), '$shippingDefaultsClass' => param('polkurier_sylius.model.shipping_defaults.class'), '$coverAddressClass' => param('polkurier_sylius.model.cover_address.class')])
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
            '$channelClass' => param('sylius.model.channel.class'),
            '$paymentMethodClass' => param('sylius.model.payment_method.class'),
            '$codPaymentMethodClass' => param('polkurier_sylius.model.cod_payment_method.class'),
            '$channelRepository' => service('sylius.repository.channel'),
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

    // QUAL-12: the one "administrator, then CSRF token" check behind the admin entry-check classes and actions.
    $services->set(AdminRequestGuard::class)
        ->args([service('security.authorization_checker'), service('security.csrf.token_manager')]);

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
            service(AdminRequestGuard::class),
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

    // Kept here on purpose: the twig.extension tag order (the draft and submission extensions come last, after the
    // Twig extensions of the checkout and the admin modules) must not change, and services/** loads before this file.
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
