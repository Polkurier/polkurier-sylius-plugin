<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Sylius\Bundle\GridBundle\Builder\Action\Action;
use Sylius\Component\Grid\Attribute\AsGridMutator;
use Sylius\Component\Grid\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Mutator\GridMutatorInterface;

/**
 * Adds the Polkurier quick action to the row actions (ADR-0026) and the bulk action to the `bulk` group (ADR-0028 K1) of
 * the Sylius admin order list.
 *
 * Mutates `sylius_admin_order`, which `sylius_admin_customer_order` extends, so the order list of a customer gets it as
 * well. The action renders itself (own template, no registration in `sylius_grid.templates.action`) and shows nothing for
 * an order without a shipment worth opening. The bulk action is a plain GET form (template registered under
 * `sylius_grid.templates.bulk_action` in the extension's prepend; a missing registration would break the list). Registered with autoconfiguration in config/services/order_list_ui.php.
 *
 * @internal
 */
#[AsGridMutator(grid: 'sylius_admin_order')]
final class OrderListShipmentActionMutator implements GridMutatorInterface
{
    public const ACTION = 'polkurier_shipment';

    public const BULK_ACTION = 'polkurier_shipments';

    public const BULK_TEMPLATE = '@PolkurierSyliusPlugin/admin/order/grid/bulk_action/polkurier_shipments.html.twig';

    public const TEMPLATE = '@PolkurierSyliusPlugin/admin/order/grid/action/polkurier_shipment.html.twig';

    /**
     * Appends the quick action to the `item` group, after the Sylius `show` action (position 50 sorts it last), and the
     * bulk action to the `bulk` group, which makes the list render the checkbox column.
     */
    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder->addAction(
            Action::create(self::ACTION, self::ACTION)
                ->setLabel('polkurier_sylius.ui.order_list.label')
                ->setTemplate(self::TEMPLATE)
                ->setPosition(50),
            'item',
        );
        $gridBuilder->addAction(
            Action::create(self::BULK_ACTION, self::BULK_ACTION)
                ->setLabel('polkurier_sylius.ui.bulk_shipments.action'),
            'bulk',
        );
    }
}
