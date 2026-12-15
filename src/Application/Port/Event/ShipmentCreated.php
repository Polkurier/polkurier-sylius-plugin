<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Event;

/**
 * A Polkurier order of a Sylius shipment exists and is recorded as `created` (audit ARCH-12).
 *
 * Published by CreateShipment after `create_order` succeeded and its result was stored, or by ReconcileShipment when a
 * `get_orders` lookup found the order of an attempt whose outcome was unknown (`reconciled` true). An order whose result
 * could not be stored is published only once a reconciliation records it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final readonly class ShipmentCreated implements ShipmentEvent
{
    /**
     * @param int                $shipmentId      Sylius shipment id
     * @param string             $externalOrderId external_order_id the plugin sent with `create_order`
     * @param string             $orderNumber     Polkurier order number (`order_number`)
     * @param list<string>       $waybills        waybill numbers known at creation; empty when the label comes later
     * @param string             $environment     `sandbox` or `production`
     * @param bool               $simulated       whether the mock transport produced the order
     * @param bool               $reconciled      whether a reconciliation, not the `create_order` answer, confirmed it
     * @param string             $correlationId   correlation id of the action in the `polkurier` log channel
     * @param \DateTimeImmutable $occurredAt      when the plugin recorded the transition
     */
    public function __construct(
        public int $shipmentId,
        public string $externalOrderId,
        public string $orderNumber,
        public array $waybills,
        public string $environment,
        public bool $simulated,
        public bool $reconciled,
        public string $correlationId,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
