<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

/**
 * Installation-wide budget of two-factor codes for one payout account (ADR-0021 W3).
 *
 * The flow counters of VerificationFlow live in one admin session, so two admins, two browsers or a cleared session
 * could each send their own codes; every register or resend may send a real SMS and opens tokens the API caps per
 * account. This budget is shared by every session of the installation and keyed by the account fingerprint
 * (VerificationFlow::accountFingerprint()), so the total stays bounded. SendVerificationCode consumes it right
 * before each register or resend call; it is not wired for the mock transport, where nothing leaves the process.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface VerificationCodeBudget
{
    /**
     * Takes one code from the account's budget.
     *
     * @param string $accountFingerprint opaque fingerprint of the Polkurier account and the canonical payout number;
     *                                   never the number itself
     *
     * @return bool false when the account used up its codes for now, so nothing may be sent
     */
    public function tryConsume(string $accountFingerprint): bool;
}
