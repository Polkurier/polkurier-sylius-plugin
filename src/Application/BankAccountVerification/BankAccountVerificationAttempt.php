<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * One `save_bank_account` call of the payout account verification, as BankAccountVerificationStore records it
 * (ADR-0021 W3). Audit data only: who submitted the statement, through which host and account, when and with what
 * result. Never the number, the code, the PIN or any API text. Verified carries no failure; every other result does.
 *
 * @internal
 */
final class BankAccountVerificationAttempt
{
    private const RESULTS = [AttemptResult::Verified, AttemptResult::Rejected, AttemptResult::NotSent, AttemptResult::Unknown];

    /**
     * @param AttemptResult       $result        Verified, Rejected, NotSent or Unknown
     * @param ApiEnvironment      $environment   environment of the profile used
     * @param string              $host          API host of that profile
     * @param string              $accountKey    SubmissionAccountKey of that profile
     * @param string              $correlationId correlation id of the call, also in logs
     * @param AttemptFailure|null $failure       sanitized failure; null for Verified only
     * @param bool                $simulated     whether the mock transport answered
     * @param int|null            $adminUserId   admin who submitted the statement
     * @param \DateTimeImmutable  $startedAt     when the call started
     * @param \DateTimeImmutable  $finishedAt    when its outcome was known
     *
     * @throws \InvalidArgumentException when the result is not a verification result or does not fit the failure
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
            throw new \InvalidArgumentException('Not a bank account verification result.');
        }
        if ((AttemptResult::Verified === $result) !== (null === $failure)) {
            throw new \InvalidArgumentException('Only a verified account carries no failure, and it never does.');
        }
    }
}
