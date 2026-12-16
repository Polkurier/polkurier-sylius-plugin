<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Moment at which the plugin marks the Sylius shipment as shipped for a Polkurier order (ADR-0034 M1).
 *
 * Sylius has no order states such as "in preparation" or "delivered", so the two order-state rules of the PrestaShop
 * module map to one question: when to apply the `sylius_shipment.ship` transition. The channel setting holds one of
 * these values; no value (null) means never, which is the default. The order shipping state and `fulfilled` follow
 * from the Sylius cascade, never from this rule.
 *
 * @internal
 */
enum AutoShipRule: string
{
    /** Right after a Polkurier order is created with at least one waybill (PrestaShop rule "after the shipment is sent"). */
    case Created = 'created';

    /** When the Polkurier status becomes in transit or delivered, whichever comes first. */
    case InTransit = 'in_transit';

    /** When the Polkurier status becomes delivered (PrestaShop rule "after the shipment is delivered"). */
    case Delivered = 'delivered';

    /**
     * Whether a Polkurier status change triggers this rule. Created is triggered by the creation itself, never by a
     * status; an unknown or missing status never triggers anything.
     */
    public function isTriggeredBy(PolkurierOrderStatus $status): bool
    {
        return in_array($status, $this->triggerStatuses(), true);
    }

    /**
     * The statuses that trigger this rule; empty for Created.
     *
     * @return list<PolkurierOrderStatus>
     */
    public function triggerStatuses(): array
    {
        return match ($this) {
            self::Created => [],
            self::InTransit => [PolkurierOrderStatus::InTransit, PolkurierOrderStatus::Delivered],
            self::Delivered => [PolkurierOrderStatus::Delivered],
        };
    }
}
