<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Event;

/**
 * The stored Polkurier status code of a created order changed (ADR-0016, audit ARCH-12).
 *
 * Published by RefreshShipmentStatus after the new status was stored, for the admin's refresh and for the automatic
 * checks of the cron run alike; a read that returns the stored code again publishes nothing. The code is the raw
 * Polkurier status code (for example `A` for cancelled in Polkurier), not a translated label.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final readonly class ShipmentStatusChanged implements ShipmentEvent
{
    /**
     * @param int                $shipmentId         Sylius shipment id
     * @param string             $externalOrderId    external_order_id of the order
     * @param string             $orderNumber        Polkurier order number
     * @param string             $environment        `sandbox` or `production`
     * @param bool               $simulated          whether the mock transport answered
     * @param string|null        $previousStatusCode code stored before; null when the order had none yet
     * @param string             $statusCode         code stored now
     * @param bool               $automatic          whether the cron run's automatic check, not the admin, read it
     * @param string             $correlationId      correlation id of the check in the `polkurier` log channel
     * @param \DateTimeImmutable $occurredAt         when the plugin recorded the transition
     */
    public function __construct(
        public int $shipmentId,
        public string $externalOrderId,
        public string $orderNumber,
        public string $environment,
        public bool $simulated,
        public ?string $previousStatusCode,
        public string $statusCode,
        public bool $automatic,
        public string $correlationId,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
