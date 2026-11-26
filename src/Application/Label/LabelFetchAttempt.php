<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * One `get_label` call of a created order, as FetchLabel hands it to ShipmentLabelStore (R7, ADR-0015 Q6).
 *
 * Only the audit data: who fetched, through which host and account, when and with what result. Never the file,
 * its size or any API text. Fetched carries no failure; every other result carries one.
 *
 * @internal
 */
final class LabelFetchAttempt
{
    private const RESULTS = [AttemptResult::Fetched, AttemptResult::Unavailable, AttemptResult::UnsupportedFormat, AttemptResult::Failed];

    /**
     * @param AttemptResult       $result        Fetched, Unavailable, UnsupportedFormat or Failed
     * @param ApiEnvironment      $environment   environment of the profile used (the recorded one)
     * @param string              $host          API host of that profile
     * @param string              $accountKey    SubmissionAccountKey of that profile
     * @param string              $correlationId correlation id of the call, also in logs
     * @param AttemptFailure|null $failure       sanitized failure; null for Fetched only
     * @param bool                $simulated     whether the mock transport answered
     * @param int|null            $adminUserId   admin who asked for the label
     * @param \DateTimeImmutable  $startedAt     when the call started
     * @param \DateTimeImmutable  $finishedAt    when its outcome was known
     *
     * @throws \InvalidArgumentException when the result is not a label result or does not fit the failure
     */
    public function __construct(
        public readonly AttemptResult $result,
        public readonly ApiEnvironment $environment,
        public readonly string $host,
        public readonly string $accountKey,
        public readonly string $correlationId,
        public readonly ?AttemptFailure $failure,
        public readonly bool $simulated,
        public readonly ?int $adminUserId,
        public readonly \DateTimeImmutable $startedAt,
        public readonly \DateTimeImmutable $finishedAt,
    ) {
        if (!\in_array($result, self::RESULTS, true)) {
            throw new \InvalidArgumentException('Not a label fetch result.');
        }
        if ((AttemptResult::Fetched === $result) !== (null === $failure)) {
            throw new \InvalidArgumentException('Only a fetched label carries no failure, and it never does.');
        }
    }
}
