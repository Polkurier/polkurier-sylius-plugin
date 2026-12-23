<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Doctor\ChannelSettingsOverview;
use Polkurier\SyliusPlugin\Application\Doctor\Check\ApiUrlPolicyCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\AutoShipBacklogCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\BulkRequestTimeCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\ChannelSettingsCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\CodMappingCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\EncryptionKeyCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\PluginVersionCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\StatusEmailBacklogCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\StatusSyncBacklogCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\StatusSyncCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\StoreCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\TokenReadabilityCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\TransportModeCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\TrustedProxiesCheck;
use Polkurier\SyliusPlugin\Application\Doctor\CodMappingOverview;
use Polkurier\SyliusPlugin\Application\Doctor\RunDiagnostics;
use Polkurier\SyliusPlugin\Application\Doctor\StoreClassifier;
use Polkurier\SyliusPlugin\Application\Port\AutoShipBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\CredentialGaps;
use Polkurier\SyliusPlugin\Application\Port\CustomerStatusMailer;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Polkurier\SyliusPlugin\Application\Port\StoredTokenStore;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Application\UpdateCheck\CheckPluginUpdate;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineChannelSettingsOverview;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineCodMappingOverview;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\CacheApiHostGuard;
use Polkurier\SyliusPlugin\Sylius\Console\DiagnoseCommand;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Offline configuration check `polkurier:diagnose` (R9 S6, ADR-0018 D7): the checks, the use case and the command.
 * Loaded by services.php through its `services/**` import, after the services it refers to are defined there.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.channel_settings_overview', DoctrineChannelSettingsOverview::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            param('polkurier_sylius.model.channel_settings.class'),
        ]);
    $services->alias(ChannelSettingsOverview::class, 'polkurier_sylius.channel_settings_overview');

    $services->set('polkurier_sylius.cod_mapping_overview', DoctrineCodMappingOverview::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            param('polkurier_sylius.model.cod_payment_method.class'),
        ]);
    $services->alias(CodMappingOverview::class, 'polkurier_sylius.cod_mapping_overview');

    $services->set(StoreClassifier::class);

    $services->set('polkurier_sylius.doctor.transport_mode', TransportModeCheck::class)
        ->args([
            '$transport' => param('polkurier_sylius.transport'),
            '$orderSubmissionEnabled' => param('polkurier_sylius.order_submission.enabled'),
        ]);
    $services->set('polkurier_sylius.doctor.api_url_policy', ApiUrlPolicyCheck::class)
        ->args([
            '$defaultUrls' => param('polkurier_sylius.default_urls'),
            '$additionalAllowedHosts' => param('polkurier_sylius.additional_allowed_hosts'),
            '$allowInsecureHttp' => param('polkurier_sylius.allow_insecure_http'),
        ]);
    $services->set('polkurier_sylius.doctor.encryption_key', EncryptionKeyCheck::class)
        ->args([
            service(TokenCipher::class),
            param('polkurier_sylius.encryption.key_path'),
        ]);
    $services->set('polkurier_sylius.doctor.token_readability', TokenReadabilityCheck::class)
        ->args([
            service(StoredTokenStore::class),
            service(TokenCipher::class),
        ]);
    $services->set('polkurier_sylius.doctor.channel_settings', ChannelSettingsCheck::class)
        ->args([
            service(ChannelSettingsOverview::class),
            service(CredentialGaps::class),
        ]);
    $services->set('polkurier_sylius.doctor.cod_mapping', CodMappingCheck::class)
        ->args([
            service(ChannelSettingsOverview::class),
            service(CodMappingOverview::class),
        ]);
    $services->set('polkurier_sylius.doctor.status_sync', StatusSyncCheck::class)
        ->args([
            service(StatusSyncHealthCheck::class),
            $builder->getParameter('polkurier_sylius.simulated'),
        ]);
    $services->set('polkurier_sylius.doctor.status_sync_backlog', StatusSyncBacklogCheck::class)
        ->args([
            service(StatusSyncBacklogReader::class),
            service(StatusSyncRunStore::class),
            service(ClockInterface::class),
            '$enabled' => param('polkurier_sylius.status_sync.enabled'),
            '$simulated' => $builder->getParameter('polkurier_sylius.simulated'),
        ]);
    $services->set('polkurier_sylius.doctor.auto_ship_backlog', AutoShipBacklogCheck::class)
        ->args([
            service(AutoShipBacklogReader::class),
            service(ClockInterface::class),
        ]);
    $services->set('polkurier_sylius.doctor.status_email_backlog', StatusEmailBacklogCheck::class)
        ->args([
            service(StatusEmailBacklogReader::class),
            service(CustomerStatusMailer::class),
            service(ClockInterface::class),
        ]);
    $services->set('polkurier_sylius.doctor.trusted_proxies', TrustedProxiesCheck::class);
    // Remembered result of the update check only (ADR-0023): the diagnosis never reads the release source.
    $services->set('polkurier_sylius.doctor.plugin_version', PluginVersionCheck::class)
        ->args([service(CheckPluginUpdate::class)]);
    // Worst bulk request time (ARCH-17): the guard wait comes from the Infrastructure guard, which the check must not import.
    $services->set('polkurier_sylius.doctor.bulk_request_time', BulkRequestTimeCheck::class)
        ->args([
            '$timeBudgetSeconds' => param('polkurier_sylius.bulk.time_budget'),
            '$totalTimeoutSeconds' => param('polkurier_sylius.timeouts.total'),
            '$guardWaitSeconds' => CacheApiHostGuard::MAX_LOCK_WAIT_SECONDS,
        ]);

    $serviceIdOf = static function (string $parameter) use ($builder): string {
        $value = $builder->getParameter($parameter);
        \assert(\is_string($value));

        return $value;
    };

    // Stores judged by the plugin's own configuration: the lock factory and the three cache pools it uses.
    $stores = [
        'lock_factory' => ['store.lock', 'Lock store', $serviceIdOf('polkurier_sylius.rate_limit.lock_factory')],
        'rate_limit_pool' => ['store.rate_limit_cache', 'Rate-limit cache pool', $serviceIdOf('polkurier_sylius.rate_limit.cache_pool')],
        'checkout_pool' => ['store.checkout_cache', 'Checkout cache pool', $serviceIdOf('polkurier_sylius.checkout.cache_pool')],
        'carrier_catalog_pool' => ['store.carrier_catalog_cache', 'Carrier catalogue cache pool', $serviceIdOf('polkurier_sylius.carrier_catalog.cache_pool')],
    ];
    $storeChecks = [];
    foreach ($stores as $name => [$id, $label, $serviceId]) {
        $storeChecks[$name] = service('polkurier_sylius.doctor.' . $name);
        $services->set('polkurier_sylius.doctor.' . $name, StoreCheck::class)
            ->args(['$id' => $id, '$label' => $label, '$store' => service($serviceId), '$classifier' => service(StoreClassifier::class)]);
    }

    $services->set(RunDiagnostics::class)
        ->args([[
            'transport' => service('polkurier_sylius.doctor.transport_mode'),
            'api_url_policy' => service('polkurier_sylius.doctor.api_url_policy'),
            'encryption_key' => service('polkurier_sylius.doctor.encryption_key'),
            'token_readability' => service('polkurier_sylius.doctor.token_readability'),
            'channel_settings' => service('polkurier_sylius.doctor.channel_settings'),
            'cod_mapping' => service('polkurier_sylius.doctor.cod_mapping'),
            'status_sync' => service('polkurier_sylius.doctor.status_sync'),
            'status_sync_backlog' => service('polkurier_sylius.doctor.status_sync_backlog'),
            'auto_ship_backlog' => service('polkurier_sylius.doctor.auto_ship_backlog'),
            'status_email_backlog' => service('polkurier_sylius.doctor.status_email_backlog'),
            'trusted_proxies' => service('polkurier_sylius.doctor.trusted_proxies'),
            'plugin_version' => service('polkurier_sylius.doctor.plugin_version'),
            'bulk_request_time' => service('polkurier_sylius.doctor.bulk_request_time'),
            ...$storeChecks,
        ]]);

    $services->set(DiagnoseCommand::class)
        ->args([service(RunDiagnostics::class)])
        ->tag('console.command');
};
