<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Event;

/**
 * A Polkurier order of a Sylius shipment is recorded as cancelled and moved to history (audit ARCH-12).
 *
 * `origin` says how the plugin learned it: the admin's `cancel_order` was confirmed by the API (CancelShipment), a
 * `get_orders` check found the order cancelled after an unknown cancellation (CheckCancellation), the admin declared it
 * cancelled after checking the Polkurier panel (ResolveCancellation), or the admin acknowledged a cancellation that a
 * status check had read from Polkurier (AcknowledgeRemoteCancellation).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final readonly class ShipmentCancelled implements ShipmentEvent
{
    /** The admin's `cancel_order` call was confirmed by the API. */
    public const ORIGIN_ADMIN = 'admin';

    /** A `get_orders` check found the order of an unknown cancellation cancelled. */
    public const ORIGIN_CHECK = 'check';

    /** The admin declared an unknown cancellation done after checking the Polkurier panel. */
    public const ORIGIN_RESOLUTION = 'resolution';

    /** The admin acknowledged a cancellation made in Polkurier and read by a status check. */
    public const ORIGIN_REMOTE = 'remote';

    /**
     * @param int                $shipmentId      Sylius shipment id
     * @param string             $externalOrderId external_order_id the plugin sent with `create_order`
     * @param string|null        $orderNumber     Polkurier order number, when known
     * @param string             $environment     `sandbox` or `production`
     * @param bool               $simulated       whether the mock transport answered
     * @param string             $origin          one of the ORIGIN_* constants
     * @param bool               $detached        whether the order was a detached one (ADR-0024), so the shipment's draft and other orders are untouched
     * @param string             $correlationId   correlation id of the action in the `polkurier` log channel
     * @param \DateTimeImmutable $occurredAt      when the plugin recorded the transition
     */
    public function __construct(
        public int $shipmentId,
        public string $externalOrderId,
        public ?string $orderNumber,
        public string $environment,
        public bool $simulated,
        public string $origin,
        public bool $detached,
        public string $correlationId,
        public \DateTimeImmutable $occurredAt,
    ) {
    }
}
