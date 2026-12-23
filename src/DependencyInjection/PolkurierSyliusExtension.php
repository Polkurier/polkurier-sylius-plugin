<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\DependencyInjection;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccount;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettings;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaults;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CodPaymentMethod;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CodPaymentMethodInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddress;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ParcelTemplate;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ParcelTemplateInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipment;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentAttempt;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentAttemptInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\Sender;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShipmentPickupPoint;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShipmentPickupPointInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMapping;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Factory\ShippingMethodMappingFactory;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\BankAccountRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelSettingsRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelShippingDefaultsRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\CodPaymentMethodRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\CoverAddressRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ParcelTemplateRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\PolkurierShipmentRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\SenderRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShipmentAttemptRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShipmentPickupPointRepository;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShippingMethodMappingRepository;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\OrderListShipmentActionMutator;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\PolkurierShipmentGrid;
use Polkurier\SyliusPlugin\Sylius\Mailer\Emails;
use Sylius\Bundle\CoreBundle\DependencyInjection\PrependDoctrineMigrationsTrait;
use Sylius\Bundle\ResourceBundle\Controller\ResourceController;
use Sylius\Bundle\ResourceBundle\DependencyInjection\Extension\AbstractResourceExtension;
use Sylius\Bundle\ResourceBundle\SyliusResourceBundle;
use Sylius\Resource\Factory\Factory;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

/**
 * Loads the plugin service definitions, registers its Sylius resources and prepends the Doctrine migrations configuration.
 *
 * @internal
 */
final class PolkurierSyliusExtension extends AbstractResourceExtension implements PrependExtensionInterface
{
    use PrependDoctrineMigrationsTrait;

    /**
     * Registers the plugin services and wires exactly one Polkurier transport.
     *
     * The `mock` transport (default) registers no HTTP client at all, so a misconfigured installation
     * cannot reach the API by accident; the `http` transport loads the SDK adapter stack with the
     * configured timeouts, host allowlist and rate-limit stores.
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var array{transport: string, order_submission: array{enabled: bool, application_id: string}, timeouts: array{connect: float, total: float}, checkout: array{timeouts: array{connect: float, total: float}, cache_pool: string, shop_budget: int, cart_attempts: array{limit: int, interval: int}, account_budget: int, client_lookups: array{limit: int, network_limit: int, interval: int}, negative_cache_ttl: int}, rate_limit: array{limit: int, interval: int, cache_pool: string, lock_factory: string}, status_sync: array{enabled: bool, requests_per_minute: int, batch_limit: int, time_limit: int}, carrier_catalog: array{cache_pool: string, stale_after: int}, pickup_windows: array{auto_fetch: bool}, update_check: array{enabled: bool}, bulk: array{max_shipments: int, label_group_size: int, time_budget: int}, default_urls: array{sandbox: string, production: string}, additional_allowed_hosts: list<string>, allow_insecure_http: bool, additional_point_services: array<string, string>, encryption: array{key_path: string}, points_map: array<string, array{script: string, stylesheet: string, base_url: string}>, admin_points_map: array{enabled: bool}} $config */
        $config = $this->processConfiguration(new Configuration(), $configs);

        $container->setParameter('polkurier_sylius.transport', $config['transport']);
        $container->setParameter('polkurier_sylius.simulated', ApiTransport::isSimulated($config['transport']));
        $container->setParameter('polkurier_sylius.order_submission.application_id', $config['order_submission']['application_id']);
        // The mock transport only simulates, so it is always allowed; the real API needs the explicit opt-in.
        $container->setParameter(
            'polkurier_sylius.order_submission.enabled',
            ApiTransport::isSimulated($config['transport']) || $config['order_submission']['enabled'],
        );
        $container->setParameter('polkurier_sylius.timeouts.connect', $config['timeouts']['connect']);
        $container->setParameter('polkurier_sylius.timeouts.total', $config['timeouts']['total']);
        $container->setParameter('polkurier_sylius.checkout.timeouts.connect', $config['checkout']['timeouts']['connect']);
        $container->setParameter('polkurier_sylius.checkout.timeouts.total', $config['checkout']['timeouts']['total']);
        $container->setParameter('polkurier_sylius.checkout.cache_pool', $config['checkout']['cache_pool']);
        $container->setParameter('polkurier_sylius.checkout.shop_budget', $config['checkout']['shop_budget']);
        $container->setParameter('polkurier_sylius.checkout.cart_attempts.limit', $config['checkout']['cart_attempts']['limit']);
        $container->setParameter('polkurier_sylius.checkout.cart_attempts.interval', $config['checkout']['cart_attempts']['interval']);
        $container->setParameter('polkurier_sylius.checkout.account_budget', 0 === $config['checkout']['account_budget'] ? null : $config['checkout']['account_budget']);
        $container->setParameter('polkurier_sylius.checkout.client_lookups.limit', $config['checkout']['client_lookups']['limit']);
        $container->setParameter('polkurier_sylius.checkout.client_lookups.network_limit', $config['checkout']['client_lookups']['network_limit']);
        $container->setParameter('polkurier_sylius.checkout.client_lookups.interval', $config['checkout']['client_lookups']['interval']);
        $container->setParameter('polkurier_sylius.checkout.negative_cache_ttl', $config['checkout']['negative_cache_ttl']);
        $container->setParameter('polkurier_sylius.rate_limit.limit', $config['rate_limit']['limit']);
        $container->setParameter('polkurier_sylius.rate_limit.interval', $config['rate_limit']['interval']);
        $container->setParameter('polkurier_sylius.rate_limit.cache_pool', $config['rate_limit']['cache_pool']);
        $container->setParameter('polkurier_sylius.rate_limit.lock_factory', $config['rate_limit']['lock_factory']);
        $container->setParameter('polkurier_sylius.status_sync.enabled', $config['status_sync']['enabled']);
        $container->setParameter('polkurier_sylius.status_sync.requests_per_minute', $config['status_sync']['requests_per_minute']);
        $container->setParameter('polkurier_sylius.status_sync.batch_limit', $config['status_sync']['batch_limit']);
        $container->setParameter('polkurier_sylius.status_sync.time_limit', $config['status_sync']['time_limit']);
        $container->setParameter('polkurier_sylius.carrier_catalog.cache_pool', $config['carrier_catalog']['cache_pool']);
        $container->setParameter('polkurier_sylius.carrier_catalog.stale_after', $config['carrier_catalog']['stale_after']);
        $container->setParameter('polkurier_sylius.pickup_windows.auto_fetch', $config['pickup_windows']['auto_fetch']);
        $container->setParameter('polkurier_sylius.update_check.enabled', $config['update_check']['enabled']);
        $container->setParameter('polkurier_sylius.bulk.max_shipments', $config['bulk']['max_shipments']);
        $container->setParameter('polkurier_sylius.bulk.label_group_size', $config['bulk']['label_group_size']);
        $container->setParameter('polkurier_sylius.bulk.time_budget', $config['bulk']['time_budget']);
        $container->setParameter('polkurier_sylius.default_urls', $config['default_urls']);
        $container->setParameter('polkurier_sylius.additional_allowed_hosts', $config['additional_allowed_hosts']);
        $container->setParameter('polkurier_sylius.allow_insecure_http', $config['allow_insecure_http']);
        $container->setParameter('polkurier_sylius.encryption.key_path', $config['encryption']['key_path']);
        $container->setParameter('polkurier_sylius.additional_point_services', $config['additional_point_services']);
        $container->setParameter('polkurier_sylius.points_map', $config['points_map']);
        $container->setParameter('polkurier_sylius.admin_points_map.enabled', $config['admin_points_map']['enabled']);

        // Registered here rather than in config.yaml, so the persistence works without extra app config.
        $this->registerResources('polkurier_sylius', SyliusResourceBundle::DRIVER_DOCTRINE_ORM, [
            'channel_settings' => [
                'classes' => [
                    'model' => ChannelSettings::class,
                    'interface' => ChannelSettingsInterface::class,
                    'repository' => ChannelSettingsRepository::class,
                    'factory' => Factory::class,
                    'controller' => ResourceController::class,
                ],
            ],
            'shipping_method_mapping' => [
                'classes' => [
                    'model' => ShippingMethodMapping::class,
                    'interface' => ShippingMethodMappingInterface::class,
                    'repository' => ShippingMethodMappingRepository::class,
                    'factory' => ShippingMethodMappingFactory::class,
                    'controller' => ResourceController::class,
                ],
            ],
            'sender' => [
                'classes' => [
                    'model' => Sender::class,
                    'interface' => SenderInterface::class,
                    'repository' => SenderRepository::class,
                    'factory' => Factory::class,
                    'controller' => ResourceController::class,
                ],
            ],
            'parcel_template' => [
                'classes' => [
                    'model' => ParcelTemplate::class,
                    'interface' => ParcelTemplateInterface::class,
                    'repository' => ParcelTemplateRepository::class,
                    'factory' => Factory::class,
                    'controller' => ResourceController::class,
                ],
            ],
            'bank_account' => [
                'classes' => [
                    'model' => BankAccount::class,
                    'interface' => BankAccountInterface::class,
                    'repository' => BankAccountRepository::class,
                    'factory' => Factory::class,
                    'controller' => ResourceController::class,
                ],
            ],
            'cover_address' => [
                'classes' => [
                    'model' => CoverAddress::class,
                    'interface' => CoverAddressInterface::class,
                    'repository' => CoverAddressRepository::class,
                    'factory' => Factory::class,
                    'controller' => ResourceController::class,
                ],
            ],
            'cod_payment_method' => [
                'classes' => [
                    'model' => CodPaymentMethod::class,
                    'interface' => CodPaymentMethodInterface::class,
                    'repository' => CodPaymentMethodRepository::class,
                    'factory' => Factory::class,
                    'controller' => ResourceController::class,
                ],
            ],
            'shipping_defaults' => [
                'classes' => [
                    'model' => ChannelShippingDefaults::class,
                    'interface' => ChannelShippingDefaultsInterface::class,
                    'repository' => ChannelShippingDefaultsRepository::class,
                    'factory' => Factory::class,
                    'controller' => ResourceController::class,
                ],
            ],
            'shipment_pickup_point' => [
                'classes' => [
                    'model' => ShipmentPickupPoint::class,
                    'interface' => ShipmentPickupPointInterface::class,
                    'repository' => ShipmentPickupPointRepository::class,
                    'factory' => Factory::class,
                ],
            ],
            'polkurier_shipment' => [
                'classes' => [
                    'model' => PolkurierShipment::class,
                    'interface' => PolkurierShipmentInterface::class,
                    'repository' => PolkurierShipmentRepository::class,
                    'factory' => Factory::class,
                    // Serves the index-only Zlecenia list route (R9 S9); no create, update or delete route exists.
                    'controller' => ResourceController::class,
                ],
            ],
            // Read-only operation log (ADR-0018 R9): rows are written through DBAL, the ORM mapping is read-only.
            'shipment_attempt' => [
                'classes' => [
                    'model' => PolkurierShipmentAttempt::class,
                    'interface' => PolkurierShipmentAttemptInterface::class,
                    'repository' => ShipmentAttemptRepository::class,
                    'factory' => Factory::class,
                    // Serves the index-only operation log route (R9 S3); no create, update or delete route exists.
                    'controller' => ResourceController::class,
                ],
            ],
        ], $container);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.php');
        $loader->load(sprintf('transport/%s.php', $config['transport']));
    }

    /**
     * Prepends the Doctrine migrations and registers the customer status e-mail in `sylius_mailer` (ADR-0027 K12) and the
     * bulk action template of the order list in `sylius_grid` (ADR-0028 K1).
     *
     * Prepended configuration has the lowest priority, so a shop's own `sylius_mailer.emails.polkurier_shipment_status`
     * (`enabled: false`, another `template` or sender) overrides it. The subject comes from the template's `subject` block.
     */
    public function prepend(ContainerBuilder $container): void
    {
        $this->prependDoctrineMigrations($container);

        if ($container->hasExtension('sylius_mailer')) {
            $container->prependExtensionConfig('sylius_mailer', [
                'emails' => [Emails::STATUS => ['template' => Emails::STATUS_TEMPLATE]],
            ]);
        }

        if ($container->hasExtension('sylius_grid')) {
            $container->prependExtensionConfig('sylius_grid', [
                'templates' => ['bulk_action' => [
                    OrderListShipmentActionMutator::BULK_ACTION => OrderListShipmentActionMutator::BULK_TEMPLATE,
                    PolkurierShipmentGrid::BULK_ACTION => PolkurierShipmentGrid::BULK_TEMPLATE,
                ]],
            ]);
        }
    }

    protected function getMigrationsNamespace(): string
    {
        return 'Polkurier\\SyliusPlugin\\Migrations';
    }

    protected function getMigrationsDirectory(): string
    {
        return '@PolkurierSyliusPlugin/src/Migrations';
    }

    /** @return list<string> */
    protected function getNamespacesOfMigrationsExecutedBefore(): array
    {
        return [
            'Sylius\Bundle\CoreBundle\Migrations',
        ];
    }
}
