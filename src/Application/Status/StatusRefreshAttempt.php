<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * The audit row of one manual status refresh, as RefreshShipmentStatus hands it to ShipmentStatusStore (R8, ADR-0016 Q6).
 *
 * Written as a `status_sync` row of `polkurier_shipment_attempt` in the same transaction as the status snapshot, so
 * the minimum interval between two refreshes and the attempt history see exactly the refreshes that were recorded.
 * Holds who refreshed, through which host and account, when and with what result; never an API text or the status
 * itself (the snapshot holds that). Failed always carries a failure, every other result none.
 *
 * @internal
 */
final class StatusRefreshAttempt
{
    private const RESULTS = [AttemptResult::Refreshed, AttemptResult::NotFound, AttemptResult::Ambiguous, AttemptResult::Failed];

    /**
     * @param AttemptResult       $result        Refreshed, NotFound, Ambiguous (only rows of another order number) or Failed
     * @param ApiEnvironment      $environment   environment recorded on the shipment
     * @param string              $host          API host of the profile used, or of the create attempt when no profile matched
     * @param string|null         $accountKey    SubmissionAccountKey of the profile used; null when no profile matched
     * @param string              $correlationId correlation id of the refresh, also in logs
     * @param AttemptFailure|null $failure       sanitized failure; set for Failed only
     * @param bool                $simulated     whether the mock transport answered
     * @param int|null            $adminUserId   admin who asked for the refresh
     * @param \DateTimeImmutable  $startedAt     when the refresh started
     * @param \DateTimeImmutable  $finishedAt    when its outcome was known
     *
     * @throws \InvalidArgumentException when the result is not a refresh result or does not fit the failure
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
        if (!\in_array($result, self::RESULTS, true)) {
            throw new \InvalidArgumentException('Not a status refresh result.');
        }
        if ((AttemptResult::Failed === $result) !== (null !== $failure)) {
            throw new \InvalidArgumentException('Only a failed refresh carries a failure, and it always does.');
        }
    }
}
