<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Event;

/**
 * A created Polkurier order was detached from its shipment's slot so an additional order can be created (ADR-0024,
 * audit ARCH-12).
 *
 * Published by StartAdditionalOrder. The order stays live in Polkurier on its own row; the shipment has a draft again.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final readonly class ShipmentDetached implements ShipmentEvent
{
    /**
     * @param int                $shipmentId      Sylius shipment id
     * @param string             $externalOrderId external_order_id of the detached order
     * @param string|null        $orderNumber     Polkurier number of the detached order, when known
     * @param string             $environment     `sandbox` or `production`
     * @param bool               $simulated       whether the mock transport produced the order
     * @param string             $correlationId   correlation id of the action in the `polkurier` log channel
     * @param \DateTimeImmutable $occurredAt      when the plugin recorded the transition
     */
    public function __construct(
        public int $shipmentId,
        public string $externalOrderId,
        public ?string $orderNumber,
        public string $environment,
        public bool $simulated,
        public string $correlationId,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
