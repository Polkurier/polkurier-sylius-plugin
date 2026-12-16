<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * One Sylius shipment that its channel's rule says to mark as shipped now (ADR-0034).
 *
 * Read model returned by AutoShipStore and handled by ApplyShipRule. It carries identifiers and the channel settings the
 * use case needs; never customer data. The rule that made it due stays inside the store, so the port exposes no domain
 * type. One entry per Sylius shipment: when several Polkurier orders of the shipment
 * qualify, the store picks the first (M5).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class DueAutoShip
{
    /**
     * @param int                $shipmentId      id of the Sylius shipment to ship
     * @param int                $orderId         id of its Sylius order
     * @param string             $externalOrderId attempt marker of the Polkurier order that triggered the rule
     * @param string             $channelCode     channel of the order
     * @param bool               $sendEmail       whether the Sylius shipment confirmation e-mail goes out with the ship (M3)
     * @param \DateTimeImmutable $eventAt         when the triggering event happened (order resolved or status changed)
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly int $orderId,
        public readonly string $externalOrderId,
        public readonly string $channelCode,
        public readonly bool $sendEmail,
        public readonly \DateTimeImmutable $eventAt,
    ) {
    }
}
