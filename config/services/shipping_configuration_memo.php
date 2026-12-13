<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\MemoizedShippingConfiguration;

/*
 * Request-scoped memo of the per-channel shipping configuration (ADR-0011 decision 12, ADR-0028 W9): every service
 * reading the ShippingConfiguration port (the shipment draft, the draft save) gets the decorator, so a page building
 * many drafts (the bulk shipping page) reads each channel setting once per request instead of once per draft.
 * Cleared on kernel.reset; never shared between requests.
 *
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.shipping_configuration.memoized', MemoizedShippingConfiguration::class)
        ->decorate('polkurier_sylius.shipping_configuration')
        ->args([service('.inner')])
        ->tag('kernel.reset', ['method' => 'reset']);
};
