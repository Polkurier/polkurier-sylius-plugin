<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Polkurier\SyliusPlugin\Sylius\Admin\Grid\Filter\OrderShipmentFilter;
use Sylius\Bundle\GridBundle\Builder\Filter\Filter;
use Sylius\Component\Grid\Attribute\AsGridMutator;
use Sylius\Component\Grid\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Mutator\GridMutatorInterface;

/**
 * Adds the "Polkurier" filter to the Sylius admin order list (ADR-0038, the filter of variant C of ADR-0026; the column
 * was withdrawn for lack of room in the table).
 *
 * Mutates `sylius_admin_order`, which `sylius_admin_customer_order` extends, so the order list of a customer gets it as
 * well. The filter is OrderShipmentFilter. Separate from OrderListShipmentActionMutator, so a shop can remove the filter
 * (`removeFilter(self::FILTER)` in its own mutator with a negative priority) and keep the action. Registered in
 * config/services/order_list_ui.php.
 *
 * @internal
 */
#[AsGridMutator(grid: 'sylius_admin_order')]
final class OrderListShipmentFilterMutator implements GridMutatorInterface
{
    public const FILTER = 'polkurier';

    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder->addFilter(
            Filter::create(self::FILTER, OrderShipmentFilter::TYPE)
                ->setLabel('polkurier_sylius.ui.order_list.filter.label'),
        );
    }
}
