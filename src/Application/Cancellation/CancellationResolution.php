<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * The administrator's resolution of an unknown cancellation, as recorded by ShipmentCancellationStore::resolve()
 * (R6b, G7): one `resolve` attempt row (result from the choice, environment and host copied from the
 * `cancel_order` row, admin, time) and the matching state change, in one transaction. Calls no API.
 *
 * @internal
 */
final class CancellationResolution
{
    /**
     * @param CancellationChoice $choice        what the admin declared
     * @param string             $correlationId correlation id of the resolution, also in logs
     * @param int|null           $adminUserId   admin who declared it (D17)
     * @param \DateTimeImmutable $at            when; also the "now" of the state guard
     */
    public function __construct(
        public readonly CancellationChoice $choice,
        public readonly string $correlationId,
        public readonly ?int $adminUserId,
        public readonly \DateTimeImmutable $at,
    ) {
    }
}
