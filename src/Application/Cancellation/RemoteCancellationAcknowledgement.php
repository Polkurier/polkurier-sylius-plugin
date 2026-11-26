<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * The administrator's acknowledgement that Polkurier reports a created order as cancelled (R8 S7, ADR-0016 Q2), as
 * recorded by ShipmentCancellationStore::acknowledgeRemoteCancellation(): one `resolve` attempt row with the result
 * `cancelled` (environment, host, external_application_id and simulated copied from the `create_order` row, admin,
 * time) and "cancelled", in one transaction. Calls no API: the status `A` was read earlier by a status check.
 *
 * @internal
 */
final class RemoteCancellationAcknowledgement
{
    /**
     * @param string             $correlationId correlation id of the acknowledgement, also in logs
     * @param int|null           $adminUserId   admin who acknowledged it (D17)
     * @param \DateTimeImmutable $at            when; becomes cancelled_at of the history row
     */
    public function __construct(
        public readonly string $correlationId,
        public readonly ?int $adminUserId,
        public readonly \DateTimeImmutable $at,
    ) {
    }
}
