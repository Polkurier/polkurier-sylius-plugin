<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\OrderList;

/**
 * Values of the "Polkurier" filter of the Sylius admin order list (ADR-0038 K3). The closed list is the whitelist: a
 * request value that is not a case is ignored, so nothing from the URL reaches the query but these constants.
 *
 * The rules follow OrderListTarget, behind the quick action's icon; OrderShipmentFilter turns each case into one
 * EXISTS / NOT EXISTS predicate.
 *
 * @internal
 */
enum OrderListFilterValue: string
{
    /** A regular draft waiting for its order: OrderListTarget::$toSend (K2). */
    case ToSend = 'to_send';

    /** A created order not cancelled by Polkurier, delivered ones included. */
    case Created = 'created';

    /** A created order with the carrier status "delivered". */
    case Delivered = 'delivered';

    /** An uncertain or stalled operation, an order cancelled by Polkurier, a delivery problem or a return (K4). */
    case Attention = 'attention';

    /** No live Polkurier order for any shipment of the order. */
    case None = 'none';

    /**
     * Reads a submitted filter value tolerantly.
     *
     * @param mixed $data the raw `criteria[polkurier]` of the request: a string, or `['value' => string]`
     *
     * @return self|null null for anything that is not exactly one of the cases
     */
    public static function fromRequest(mixed $data): ?self
    {
        if (\is_array($data)) {
            $data = $data['value'] ?? null;
        }

        return \is_string($data) ? self::tryFrom($data) : null;
    }

    /** Translation key of the case's label. */
    public function label(): string
    {
        return 'polkurier_sylius.ui.order_list.filter.' . $this->value;
    }
}
