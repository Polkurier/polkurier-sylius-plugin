<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\VerificationBudgetDecision;

/**
 * Installation-wide budget of two-factor codes for one Polkurier account (ADR-0021 W3, SEC-20).
 *
 * The flow counters of VerificationFlow live in one admin session, so two admins, two browsers, a cleared session or
 * flows for several payout numbers could each send their own codes; every register or resend may send a real SMS and
 * opens tokens the API caps per account. This budget is shared by every session and every number of the account
 * (keyed by SubmissionAccountKey), so the total stays bounded. SendVerificationCode consumes it right before each
 * register or resend call; it is not wired for the mock transport, where nothing leaves the process.
 *
 * SendVerificationCode fails open: on Unavailable the code is still sent (the per-flow limits apply); only Exhausted
 * stops it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface VerificationCodeBudget
{
    /**
     * Takes one code from the account's budget.
     *
     * @param string $accountKey SubmissionAccountKey of the Polkurier account (an opaque hash, never the login or a
     *                           payout number)
     *
     * @return VerificationBudgetDecision Granted when the code may be sent, Exhausted when the account used up its
     *                                    codes for now, Unavailable when the budget could not be checked
     */
    public function tryConsume(string $accountKey): VerificationBudgetDecision;
}
