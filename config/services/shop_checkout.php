<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\PickupPoint\MapTokens;
use Polkurier\SyliusPlugin\Application\PickupPoint\PickupPointLookups;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\CheckoutClientLimiter;
use Polkurier\SyliusPlugin\Application\Port\CustomerPickupPointReader;
use Polkurier\SyliusPlugin\Application\Port\CustomerTrackingReader;
use Polkurier\SyliusPlugin\Application\Port\MapTokenIssuer;
use Polkurier\SyliusPlugin\Application\Port\PickupPointDirectory;
use Polkurier\SyliusPlugin\Application\Port\ShopApiBudget;
use Polkurier\SyliusPlugin\Application\Port\SimulatedPickupPointCatalog;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineCustomerPickupPointReader;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineCustomerTrackingReader;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget\RateLimiterCheckoutClientLimiter;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget\RateLimiterShopApiBudget;
use Polkurier\SyliusPlugin\Sylius\PickupPoint\PointsMapAssets;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\CartPickupPointSelector;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointRequirement;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PointMethodResolver;
use Polkurier\SyliusPlugin\Sylius\Shop\EventListener\CheckoutCompletionPickupPointListener;
use Polkurier\SyliusPlugin\Sylius\Shop\Form\Extension\SelectShippingTypeExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\CarrierLogoExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\CarrierLogoRuntime;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\Component\PickupPointComponent;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\CustomerPickupPointExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\CustomerPickupPointRuntime;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\OrderTrackingExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\OrderTrackingRuntime;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\PickupPointExtension;
use Polkurier\SyliusPlugin\Sylius\Shop\Twig\PickupPointRuntime;
use Polkurier\SyliusPlugin\Sylius\Shop\Validator\PickupPointChosenValidator;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/*
 * Shop checkout pickup points (ADR-0009), carrier logos (ADR-0020) and customer tracking (ADR-0025): limiters, lookups,
 * validation, Twig runtimes and the shipping step component.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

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
            '$transport' => param('polkurier_sylius.transport'),
            '$negativeCacheTtl' => param('polkurier_sylius.checkout.negative_cache_ttl'),
            '$logger' => service('logger'),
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

    // Map tokens for the admin shipment draft (ADR-0012 P3): the same cache pool and transport as the checkout, so both
    // share the cached token and the pause after a failure, but no client limiter and no shop budget (an administrator's
    // click is not shop traffic). The admin issuer, aliased by the transport file, runs on the admin executor.
    $services->set('polkurier_sylius.map_tokens.admin', MapTokens::class)
        ->args([
            service('polkurier_sylius.map_token_issuer.admin'),
            '$clientLimiter' => null,
            '$budget' => null,
            '$pool' => service($builder->getParameter('polkurier_sylius.checkout.cache_pool')),
            '$clock' => service(ClockInterface::class),
            '$transport' => param('polkurier_sylius.transport'),
            '$logger' => service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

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
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(CustomerTrackingReader::class, 'polkurier_sylius.customer_tracking_reader');

    // Pickup point of a placed order for its customer (ADR-0035): one query per order, no API call; the points the sent
    // orders go to, or the checkout point while none was sent (K5).
    $services->set('polkurier_sylius.customer_pickup_point_reader', DoctrineCustomerPickupPointReader::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(CustomerPickupPointReader::class, 'polkurier_sylius.customer_pickup_point_reader');

    $services->set('polkurier_sylius.twig.extension.customer_pickup_point', CustomerPickupPointExtension::class)
        ->tag('twig.extension');

    $services->set(CustomerPickupPointRuntime::class)
        ->args([service(CustomerPickupPointReader::class), service('sylius.context.customer'), service('logger')])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset'])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set('polkurier_sylius.twig.extension.order_tracking', OrderTrackingExtension::class)
        ->tag('twig.extension');

    $services->set(OrderTrackingRuntime::class)
        ->args([service(CustomerTrackingReader::class), service('sylius.context.customer'), service('logger')])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset'])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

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
};
