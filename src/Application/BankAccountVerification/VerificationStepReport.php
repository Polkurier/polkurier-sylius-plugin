<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Outcome of one step of the payout account verification, as the admin controllers present it (ADR-0021 W3).
 *
 * `flow` is the state to keep in the session for the next step; null means the session entry is cleared (the flow
 * ended or must start again). No number, code, PIN or API text is part of it.
 *
 * @internal
 */
final class VerificationStepReport
{
    /**
     * @param BeginVerificationOutcome|SendCodeOutcome|ConfirmVerificationOutcome $outcome       how the step ended
     * @param string                                                              $correlationId id in logs and, for a confirmation, in the attempt row
     * @param VerificationFlow|null                                               $flow          state for the next step; null clears it
     * @param AttemptFailure|null                                                 $failure       sanitized failure of an API call, when one failed
     * @param ApiEnvironment|null                                                 $environment   environment of the profile used, when resolved
     * @param bool                                                                $simulated     whether the mock transport answered
     */
    public function __construct(
        public readonly BeginVerificationOutcome|SendCodeOutcome|ConfirmVerificationOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?VerificationFlow $flow = null,
        public readonly ?AttemptFailure $failure = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
    ) {
    }
}
