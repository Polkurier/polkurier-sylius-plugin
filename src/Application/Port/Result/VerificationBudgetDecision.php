<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Answer of an installation-wide budget of the payout account verification (VerificationCodeBudget,
 * VerificationPinBudget; ADR-0021 W3).
 *
 * A budget only reports what it knows; the use case decides what an answer it could not get means. The code budget
 * lets the SMS go when the budget is Unavailable (the per-flow limits still apply), the PIN budget does not send the
 * PIN, because a PIN the plugin cannot count may lock bank account editing of the whole Polkurier account.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
enum VerificationBudgetDecision: string
{
    /** One unit was taken from the account's budget; the call may go. */
    case Granted = 'granted';

    /** The account used up its budget for now; nothing may be sent. */
    case Exhausted = 'exhausted';

    /** The budget could not be checked (storage failure); nothing was taken, the caller applies its failure policy. */
    case Unavailable = 'unavailable';
}
