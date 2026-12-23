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
use Polkurier\SyliusPlugin\Application\Port\SimulatedPickupPointCatalog;
use Polkurier\SyliusPlugin\Application\Port\TwoFactorChallenges;
use Polkurier\SyliusPlugin\Application\Port\Valuation;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockBankAccountVerification;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockCarrierCatalog;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockConnectionTester;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockLabelProvider;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockMapTokenIssuer;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockOrderCancellation;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockOrderQuery;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockOrderSubmission;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockPickupPointDirectory;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockPickupWindows;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockProtocolProvider;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockTwoFactorChallenges;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock\MockValuation;
use Polkurier\SyliusPlugin\Infrastructure\UpdateCheck\LocalPluginReleaseSource;
use Psr\Clock\ClockInterface;

/*
 * Transport "mock" (default): every port answers locally and flags its results as simulated.
 * No HTTP client, SDK facade or rate-limit guard is registered.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.connection_tester.mock', MockConnectionTester::class)
        ->args([service(ClockInterface::class)]);

    $services->alias(ConnectionTester::class, 'polkurier_sylius.connection_tester.mock');

    $services->set('polkurier_sylius.carrier_catalog.mock', MockCarrierCatalog::class);
    $services->alias(CarrierCatalog::class, 'polkurier_sylius.carrier_catalog.mock');

    $services->set('polkurier_sylius.pickup_point_directory.mock', MockPickupPointDirectory::class);
    $services->alias(PickupPointDirectory::class, 'polkurier_sylius.pickup_point_directory.mock');
    $services->alias(SimulatedPickupPointCatalog::class, 'polkurier_sylius.pickup_point_directory.mock');

    $services->set('polkurier_sylius.map_token_issuer.mock', MockMapTokenIssuer::class);
    $services->alias(MapTokenIssuer::class, 'polkurier_sylius.map_token_issuer.mock');

    $services->set('polkurier_sylius.valuation.mock', MockValuation::class);
    $services->alias(Valuation::class, 'polkurier_sylius.valuation.mock');

    // Simulated create_order (R6); outcome markers in the parcel description, see MockOrderSubmission.
    $services->set('polkurier_sylius.order_submission.mock', MockOrderSubmission::class);
    $services->alias(OrderSubmission::class, 'polkurier_sylius.order_submission.mock');

    // R6 S3 reconciliation read (E12 markers: [mock:lost], [mock:twins], [mock:void]) and the R6b cancellation
    // check (G13 markers: [mock:cancel-lost], [mock:cancel-refused], [mock:cancel-gone]).
    $services->set('polkurier_sylius.order_query.mock', MockOrderQuery::class);
    $services->alias(OrderQuery::class, 'polkurier_sylius.order_query.mock');

    // R6b cancel_order (G13 markers [mock:cancel-lost|refused|gone|not-sent] in the frozen description).
    $services->set('polkurier_sylius.order_cancellation.mock', MockOrderCancellation::class);
    $services->alias(OrderCancellation::class, 'polkurier_sylius.order_cancellation.mock');

    $services->set('polkurier_sylius.label_provider.mock', MockLabelProvider::class);
    $services->alias(LabelProvider::class, 'polkurier_sylius.label_provider.mock');
    // ADR-0028 K14: the same adapter sends the combined get_label of several orders of one account.
    $services->alias(LabelBundleProvider::class, 'polkurier_sylius.label_provider.mock');

    // R7b (ADR-0033) markers in the create description: [mock:protocol-not-sent], [mock:protocol-broken], [mock:protocol-pending].
    $services->set('polkurier_sylius.protocol_provider.mock', MockProtocolProvider::class);
    $services->alias(ProtocolProvider::class, 'polkurier_sylius.protocol_provider.mock');
    $services->alias(ProtocolBundleProvider::class, 'polkurier_sylius.protocol_provider.mock');

    // ADR-0021 W3 markers in the local account label: [mock:verified], [mock:in-book], [mock:pin] (PIN 1234),
    // [mock:save-unknown]; [mock:no-phone], [mock:max-tokens], [mock:expired] for the code. Valid code 123456.
    $services->set('polkurier_sylius.bank_account_verification.mock', MockBankAccountVerification::class);
    $services->alias(BankAccountVerification::class, 'polkurier_sylius.bank_account_verification.mock');

    $services->set('polkurier_sylius.two_factor_challenges.mock', MockTwoFactorChallenges::class)
        ->args([service(ClockInterface::class)]);
    $services->alias(TwoFactorChallenges::class, 'polkurier_sylius.two_factor_challenges.mock');

    $services->set('polkurier_sylius.pickup_windows.mock', MockPickupWindows::class)
        ->args([service(ClockInterface::class)]);
    $services->alias(PickupWindows::class, 'polkurier_sylius.pickup_windows.mock');

    $services->alias('polkurier_sylius.pickup_point_directory.admin', 'polkurier_sylius.pickup_point_directory.mock');
    $services->alias('polkurier_sylius.map_token_issuer.admin', 'polkurier_sylius.map_token_issuer.mock');

    // Plugin update check (ADR-0023): the mock transport never calls Packagist, so no release is ever known.
    $services->set('polkurier_sylius.plugin_release_source.local', LocalPluginReleaseSource::class);
    $services->alias(PluginReleaseSource::class, 'polkurier_sylius.plugin_release_source.local');
};
