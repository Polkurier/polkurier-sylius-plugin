<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * One row of the attempt history `polkurier_shipment_attempt`, for the admin's audit view (R6).
 *
 * Holds the identity, outcome and safe error taxonomy of one operation on a shipment; never request or
 * response bodies, API texts, credentials or recipient data.
 *
 * @internal
 */
final class AttemptRecord
{
    /**
     * @param int                     $id                    attempt id
     * @param AttemptOperation        $operation             create_order, get_orders (reconciliation) or release (manual, no API call)
     * @param ApiEnvironment          $environment           environment used
     * @param string                  $host                  API host used
     * @param string                  $externalApplicationId external_application_id sent
     * @param string                  $externalOrderId       external_order_id of the create_order attempt concerned
     * @param string                  $correlationId         correlation id, also present in logs
     * @param AttemptResult           $result                outcome
     * @param AttemptFailure|null     $failure               safe error taxonomy, null on success or while pending
     * @param bool                    $simulated             whether the mock transport answered
     * @param int|null                $adminUserId           admin who triggered it, null when unknown or deleted
     * @param \DateTimeImmutable      $startedAt             when it was recorded
     * @param \DateTimeImmutable|null $finishedAt            when the outcome was recorded
     * @param string|null             $accountKey            SubmissionAccountKey of the profile used; null for a release and for rows older than S3
     */
    public function __construct(
        public readonly int $id,
        public readonly AttemptOperation $operation,
        public readonly ApiEnvironment $environment,
        public readonly string $host,
        public readonly string $externalApplicationId,
        public readonly string $externalOrderId,
        public readonly string $correlationId,
        public readonly AttemptResult $result,
        public readonly ?AttemptFailure $failure,
        public readonly bool $simulated,
        public readonly ?int $adminUserId,
        public readonly \DateTimeImmutable $startedAt,
        public readonly ?\DateTimeImmutable $finishedAt = null,
        public readonly ?string $accountKey = null,
    ) {
    }
}
