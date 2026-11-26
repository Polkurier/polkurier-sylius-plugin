<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Sylius\Admin\Grid\PolkurierShipmentGrid;

/*
 * Admin "Zlecenia" list (R9 S9, ADR-0018 D2): the read-only grid of Polkurier shipments. Its exact-match filter is
 * registered in operation_log.php.
 */
return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(PolkurierShipmentGrid::class)
        ->args([param('sylius.model.channel.class')])
        ->autoconfigure();
};
