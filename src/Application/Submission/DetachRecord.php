<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * The admin's detach of a created order from the shipment's slot, as recorded by ShipmentSubmissionStore::detach()
 * (ADR-0024, decisions H1, H5, H13).
 *
 * Built by StartAdditionalOrder inside the shipment lock. The store copies the order into an inactive `created` row,
 * returns the slot to `draft` for the additional order and adds a `detach` attempt row carrying the correlation id,
 * the admin and the time; no API is called and nothing of the recipient is recorded.
 *
 * @internal
 */
final class DetachRecord
{
    /**
     * @param string             $correlationId correlation id of the detach, also in logs
     * @param int|null           $adminUserId   admin who started the additional order (D17)
     * @param \DateTimeImmutable $at            time of the detach
     */
    public function __construct(
        public readonly string $correlationId,
        public readonly ?int $adminUserId,
        public readonly \DateTimeImmutable $at,
    ) {
    }
}
