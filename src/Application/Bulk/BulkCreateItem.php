<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;

/**
 * One shipment the admin ticked on the bulk page, as BulkCreateShipments receives it (ADR-0028 invariant 2).
 *
 * Carries what the page confirmed for the row (request fingerprint and account target key, both compared inside
 * CreateShipment) and a lazy draft factory: the draft is rebuilt from the order and the saved edits only when the row
 * is actually started, right before its own call, never from the bulk form.
 *
 * @internal
 */
final class BulkCreateItem
{
    /**
     * @param int                     $shipmentId     Sylius shipment id
     * @param string                  $channelCode    channel of the order, whose profile is used and which a bench applies to
     * @param string                  $fingerprint    RequestSnapshot::fingerprint() of the request shown on the page
     * @param string                  $target         ConfirmationTarget::key() of the account shown on the page
     * @param \Closure(): ShipmentDraft $draft        builds the draft of the shipment; called at most once, just before the row is sent
     * @param bool                    $cashOnDelivery whether the row's request has cash on delivery (the 35/36 bench, K10)
     * @param string                  $serviceCode    Polkurier carrier service of the row's request (the 45 bench); '' when unknown, which is never benched
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly string $channelCode,
        public readonly string $fingerprint,
        public readonly string $target,
        public readonly \Closure $draft,
        public readonly bool $cashOnDelivery,
        public readonly string $serviceCode = '',
    ) {
    }
}
