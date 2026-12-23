<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\OrderShipmentStatesReader;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\OrderShipmentFilterType;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\Filter\OrderShipmentFilter;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\OrderListShipmentActionMutator;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\OrderListShipmentFilterMutator;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\OrderListActionExtension;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\OrderListActionRuntime;
use Symfony\Component\Clock\ClockInterface;

/*
 * Quick action on the Sylius admin order list (ADR-0026): the grid mutator that adds the row action and the Twig
 * function behind its template. The reader behind it (OrderShipmentStatesReader) is registered in order_list.php.
 * The "Polkurier" filter of the same list (ADR-0038): its grid mutator and the filter type with its form.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(OrderListShipmentActionMutator::class)
        ->autoconfigure();

    $services->set(OrderListActionExtension::class)
        ->tag('twig.extension');

    $services->set(OrderListShipmentFilterMutator::class)
        ->autoconfigure();

    $services->set(OrderListActionRuntime::class)
        ->args([service(OrderShipmentStatesReader::class), service(ClockInterface::class)])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Rendered with the Sylius admin select filter template; the filter whitelists the raw request value itself.
    $services->set(OrderShipmentFilter::class)
        ->args([
            '$shipmentClass' => param('polkurier_sylius.model.polkurier_shipment.class'),
            '$mappingClass' => param('polkurier_sylius.model.shipping_method_mapping.class'),
            '$clock' => service(ClockInterface::class),
        ])
        ->tag('sylius.grid_filter', [
            'type' => OrderShipmentFilter::TYPE,
            'form_type' => OrderShipmentFilterType::class,
            'template' => '@SyliusAdmin/shared/grid/filter/select.html.twig',
        ]);
};
