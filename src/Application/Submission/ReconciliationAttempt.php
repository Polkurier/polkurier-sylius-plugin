<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * One `get_orders` reconciliation of a `create_order` attempt, as recorded in `polkurier_shipment_attempt`
 * (R6 S3, decision E1).
 *
 * Written by ShipmentSubmissionStore::recordReconciliation() or ::markReconciled() after the call, in the
 * same transaction as any state change: the call only reads, so no intent record precedes it. R6b reuses it for
 * the `get_orders` check of an unknown cancellation (ShipmentCancellationStore::recordCheck()), which may also end
 * in StillActive. Holds the safe
 * failure taxonomy only, never order numbers, API texts or recipient data.
 *
 * @internal
 */
final class ReconciliationAttempt
{
    /**
     * @param AttemptResult           $result        Reconciled, NotFound, FoundCancelled, Ambiguous, Failed or StillActive (R6b)
     * @param ApiEnvironment          $environment   environment of the profile used (the recorded one)
     * @param string                  $host          API host of that profile
     * @param string|null             $accountKey    SubmissionAccountKey of that profile
     * @param string                  $correlationId correlation id of this check, also in logs
     * @param AttemptFailure|null     $failure       set for Failed only
     * @param bool                    $simulated     whether the mock transport answered
     * @param int|null                $adminUserId   admin who asked for the check
     * @param \DateTimeImmutable      $startedAt     when the check started
     * @param \DateTimeImmutable      $finishedAt    when its outcome was known; also the "now" of the state guard
     */
    public function __construct(
        public readonly AttemptResult $result,
        public readonly ApiEnvironment $environment,
        public readonly string $host,
        public readonly ?string $accountKey,
        public readonly string $correlationId,
        public readonly ?AttemptFailure $failure,
        public readonly bool $simulated,
        public readonly ?int $adminUserId,
        public readonly \DateTimeImmutable $startedAt,
        public readonly \DateTimeImmutable $finishedAt,
    ) {
        if (!\in_array($result, [AttemptResult::Reconciled, AttemptResult::NotFound, AttemptResult::FoundCancelled, AttemptResult::Ambiguous, AttemptResult::Failed, AttemptResult::StillActive], true)) {
            throw new \InvalidArgumentException('Not a reconciliation result.');
        }
        if ((AttemptResult::Failed === $result) !== (null !== $failure)) {
            throw new \InvalidArgumentException('Only a failed check carries a failure, and it always does.');
        }
    }
}
