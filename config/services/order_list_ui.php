<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\OrderShipmentStatesReader;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\OrderListShipmentActionMutator;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\OrderListActionExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\OrderListActionRuntime;

/*
 * Quick action on the Sylius admin order list (ADR-0026): the grid mutator that adds the row action and the Twig
 * function behind its template. The reader behind it (OrderShipmentStatesReader) is registered in order_list.php.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(OrderListShipmentActionMutator::class)
        ->autoconfigure();

    $services->set(OrderListActionExtension::class)
        ->tag('twig.extension');

    $services->set(OrderListActionRuntime::class)
        ->args([service(OrderShipmentStatesReader::class)])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);
};
