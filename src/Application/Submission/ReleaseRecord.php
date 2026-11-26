<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * A manual release of an `unknown` attempt, as recorded in `polkurier_shipment_attempt` (R6 S3, D16, D17).
 *
 * ShipmentSubmissionStore::release() moves the row back to `draft` (submission columns and the frozen request
 * cleared, draft overrides kept, decision E7), sets the `create_order` attempt to Released and adds a `release`
 * row carrying the basis, the admin and the time.
 *
 * @internal
 */
final class ReleaseRecord
{
    /**
     * @param ReleaseBasis       $basis         verified by a check, or declared by the admin
     * @param string             $correlationId correlation id of the release, also in logs
     * @param int|null           $adminUserId   admin who released
     * @param \DateTimeImmutable $at            time of the release; also the "now" of the state guard
     */
    public function __construct(
        public readonly ReleaseBasis $basis,
        public readonly string $correlationId,
        public readonly ?int $adminUserId,
        public readonly \DateTimeImmutable $at,
    ) {
    }
}
