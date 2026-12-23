<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\BankAccountVerification;
use Polkurier\SyliusPlugin\Application\Port\CarrierCatalog;
use Polkurier\SyliusPlugin\Application\Port\ConnectionTester;
use Polkurier\SyliusPlugin\Application\Port\LabelBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\LabelProvider;
use Polkurier\SyliusPlugin\Application\Port\MapTokenIssuer;
use Polkurier\SyliusPlugin\Application\Port\OrderCancellation;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\OrderSubmission;
use Polkurier\SyliusPlugin\Application\Port\PickupPointDirectory;
use Polkurier\SyliusPlugin\Application\Port\PickupWindows;
use Polkurier\SyliusPlugin\Application\Port\PluginReleaseSource;
use Polkurier\SyliusPlugin\Application\Port\ProtocolBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\ProtocolProvider;
use Polkurier\SyliusPlugin\Application\Port\TwoFactorChallenges;
use Polkurier\SyliusPlugin\Application\Port\Valuation;
use Polkurier\SyliusPlugin\Infrastructure\Packagist\PackagistReleaseSource;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\ApiHostGuard;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\CacheApiHostGuard;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\ProfileClientFactory;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkBankAccountVerification;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkCallExecutor;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkCarrierCatalog;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkConnectionTester;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkExceptionMapper;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkLabelProvider;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkMapTokenIssuer;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkOrderCancellation;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkOrderQuery;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkOrderSubmission;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkPickupPointDirectory;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkPickupWindows;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkProtocolProvider;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkShipmentMessageFactory;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkTwoFactorChallenges;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkValuation;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkWebserviceFactory;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/*
 * Transport "http": the Polkurier SDK over a dedicated Symfony HttpClient, behind the host
 * allowlist and the shared rate-limit guard. Whether a channel actually sends anything still
 * depends on its own active environment and profile (second opt-in, per channel).
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    // Own client: the application's default http_client options (base URI, headers, proxies) must
    // not leak into API calls; per-profile options are applied by ProfileClientFactory.
    $services->set('polkurier_sylius.http_client')
        ->class(\Symfony\Contracts\HttpClient\HttpClientInterface::class)
        ->factory([HttpClient::class, 'create']);

    $services->set('polkurier_sylius.profile_client_factory', ProfileClientFactory::class)
        ->args([
            service('polkurier_sylius.http_client'),
            '$connectTimeoutSeconds' => param('polkurier_sylius.timeouts.connect'),
            '$totalTimeoutSeconds' => param('polkurier_sylius.timeouts.total'),
        ]);

    $services->set('polkurier_sylius.sdk_webservice_factory', SdkWebserviceFactory::class)
        ->args([service('polkurier_sylius.profile_client_factory')]);

    $services->set('polkurier_sylius.api_guard.budget_storage', CacheStorage::class)
        ->args([service($builder->getParameter('polkurier_sylius.rate_limit.cache_pool'))]);

    $services->set('polkurier_sylius.api_guard.budget', RateLimiterFactory::class)
        ->args([
            [
                'id' => 'polkurier_sylius_api',
                'policy' => 'sliding_window',
                'limit' => param('polkurier_sylius.rate_limit.limit'),
                'interval' => sprintf('%d seconds', $builder->getParameter('polkurier_sylius.rate_limit.interval')),
            ],
            service('polkurier_sylius.api_guard.budget_storage'),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
        ]);

    $services->set('polkurier_sylius.api_guard', CacheApiHostGuard::class)
        ->args([
            service($builder->getParameter('polkurier_sylius.rate_limit.cache_pool')),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service('polkurier_sylius.api_guard.budget'),
            service(ClockInterface::class),
        ])
        ->arg('$logger', service('logger'))
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ApiHostGuard::class, 'polkurier_sylius.api_guard');

    $services->set('polkurier_sylius.sdk_exception_mapper', SdkExceptionMapper::class);

    $services->set('polkurier_sylius.sdk_call_executor', SdkCallExecutor::class)
        ->args([
            service('polkurier_sylius.sdk_webservice_factory'),
            service('polkurier_sylius.api_url_policy'),
            service('polkurier_sylius.api_guard'),
            service('polkurier_sylius.sdk_exception_mapper'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set('polkurier_sylius.connection_tester.http', SdkConnectionTester::class)
        ->args([service('polkurier_sylius.sdk_call_executor')]);

    $services->alias(ConnectionTester::class, 'polkurier_sylius.connection_tester.http');

    $services->set('polkurier_sylius.carrier_catalog.http', SdkCarrierCatalog::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(CarrierCatalog::class, 'polkurier_sylius.carrier_catalog.http');

    $services->set('polkurier_sylius.shipment_message_factory', SdkShipmentMessageFactory::class);

    $services->set('polkurier_sylius.valuation.http', SdkValuation::class)
        ->args([
            service('polkurier_sylius.sdk_call_executor'),
            service('polkurier_sylius.shipment_message_factory'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(Valuation::class, 'polkurier_sylius.valuation.http');

    // create_order (R6). The use case refuses to call it unless polkurier_sylius.order_submission.enabled is true.
    $services->set('polkurier_sylius.order_submission.http', SdkOrderSubmission::class)
        ->args([
            service('polkurier_sylius.sdk_call_executor'),
            service('polkurier_sylius.shipment_message_factory'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(OrderSubmission::class, 'polkurier_sylius.order_submission.http');

    // get_orders (R6 S3, R8): reconciliation and status sync; read-only, one page, no retry.
    $services->set('polkurier_sylius.order_query.http', SdkOrderQuery::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger'), service(ClockInterface::class)])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(OrderQuery::class, 'polkurier_sylius.order_query.http');

    // cancel_order (R6b): one call, no retry; the use case records its intent first.
    $services->set('polkurier_sylius.order_cancellation.http', SdkOrderCancellation::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(OrderCancellation::class, 'polkurier_sylius.order_cancellation.http');

    $services->set('polkurier_sylius.label_provider.http', SdkLabelProvider::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(LabelProvider::class, 'polkurier_sylius.label_provider.http');
    // ADR-0028 K14: the same adapter sends the combined get_label of several orders of one account.
    $services->alias(LabelBundleProvider::class, 'polkurier_sylius.label_provider.http');

    // R7b (ADR-0033): the handover protocol of one order, `get_protocol`.
    $services->set('polkurier_sylius.protocol_provider.http', SdkProtocolProvider::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ProtocolProvider::class, 'polkurier_sylius.protocol_provider.http');
    $services->alias(ProtocolBundleProvider::class, 'polkurier_sylius.protocol_provider.http');

    // Payout account verification (ADR-0021 W3): own thin service on requestRawArray (no `default` field).
    $services->set('polkurier_sylius.bank_account_verification.http', SdkBankAccountVerification::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(BankAccountVerification::class, 'polkurier_sylius.bank_account_verification.http');

    // Every register sends a real SMS: the use case registers only on an explicit click.
    $services->set('polkurier_sylius.two_factor_challenges.http', SdkTwoFactorChallenges::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(TwoFactorChallenges::class, 'polkurier_sylius.two_factor_challenges.http');

    $services->set('polkurier_sylius.pickup_windows.http', SdkPickupWindows::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(PickupWindows::class, 'polkurier_sylius.pickup_windows.http');

    // Admin-side directory (sender point confirmation): an admin waits, not a customer, so it uses the admin executor.
    $services->set('polkurier_sylius.pickup_point_directory.admin', SdkPickupPointDirectory::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    // Checkout calls: a customer waits for them, so they get their own short time limits (ADR-0009, decision 14)
    // but share the host allowlist and the rate-limit guard. The session is released before the call (PERF-01).
    $services->set('polkurier_sylius.checkout_profile_client_factory', ProfileClientFactory::class)
        ->args([
            service('polkurier_sylius.http_client'),
            '$connectTimeoutSeconds' => param('polkurier_sylius.checkout.timeouts.connect'),
            '$totalTimeoutSeconds' => param('polkurier_sylius.checkout.timeouts.total'),
        ]);

    $services->set('polkurier_sylius.checkout_sdk_webservice_factory', SdkWebserviceFactory::class)
        ->args([service('polkurier_sylius.checkout_profile_client_factory')]);

    $services->set('polkurier_sylius.checkout_sdk_call_executor', SdkCallExecutor::class)
        ->args([
            service('polkurier_sylius.checkout_sdk_webservice_factory'),
            service('polkurier_sylius.api_url_policy'),
            service('polkurier_sylius.api_guard'),
            service('polkurier_sylius.sdk_exception_mapper'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set('polkurier_sylius.pickup_point_directory.http', SdkPickupPointDirectory::class)
        ->args([service('polkurier_sylius.checkout_sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(PickupPointDirectory::class, 'polkurier_sylius.pickup_point_directory.http');

    $services->set('polkurier_sylius.map_token_issuer.http', SdkMapTokenIssuer::class)
        ->args([service('polkurier_sylius.checkout_sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(MapTokenIssuer::class, 'polkurier_sylius.map_token_issuer.http');

    // Map token of the admin shipment draft (ADR-0012 P3): an admin waits, not a customer, so it uses the admin executor.
    $services->set('polkurier_sylius.map_token_issuer.admin', SdkMapTokenIssuer::class)
        ->args([service('polkurier_sylius.sdk_call_executor'), service('logger')])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    // Plugin update check (ADR-0023): one anonymous GET to Packagist per check. Own client again, so application-wide
    // http_client options cannot leak into it; per-request limits are set by PackagistReleaseSource. Not part of the
    // Polkurier API budget and host allowlist (it never reaches a Polkurier host).
    $services->set('polkurier_sylius.update_check.http_client')
        ->class(\Symfony\Contracts\HttpClient\HttpClientInterface::class)
        ->factory([HttpClient::class, 'create']);
    $services->set('polkurier_sylius.plugin_release_source.packagist', PackagistReleaseSource::class)
        ->args([service('polkurier_sylius.update_check.http_client')]);
    $services->alias(PluginReleaseSource::class, 'polkurier_sylius.plugin_release_source.packagist');
};
