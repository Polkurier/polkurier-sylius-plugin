<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * How submitting the statement with the two-factor code ended (ADR-0021 W3).
 *
 * @internal
 */
enum ConfirmVerificationOutcome: string
{
    /** save_bank_account answered the account as verified. */
    case Verified = 'verified';

    /** A fresh read found the account verified already; nothing was saved. */
    case AlreadyVerified = 'already_verified';

    /** The code was wrong; the admin may type it again while the token lives. */
    case InvalidCode = 'invalid_code';

    /** The token expired or took too many wrong codes; a new code must be sent. */
    case ChallengeExpired = 'challenge_expired';

    /** The account needs its bank account PIN (FORBIDDEN); the code is still valid. */
    case PinRequired = 'pin_required';

    /** The PIN is blocked after too many attempts (PIN_ATTEMPTS_EXCEEDED); the flow ends. */
    case PinBlocked = 'pin_blocked';

    /**
     * The flow (or the account across the installation) used up the PIN attempts the plugin allows, before Polkurier
     * would block bank account editing of the whole account; the flow ends.
     */
    case PinAttemptsUsedUp = 'pin_attempts_used_up';

    /** Another request is checking the PIN or saving the same account; try again in a moment. */
    case Busy = 'busy';

    /** The API wants the statement accepted again (BANK_ACCOUNT_OWNERSHIP_STATEMENT_REQUIRED); the code is kept. */
    case StatementRequired = 'statement_required';

    /** The code field was empty; nothing was sent. */
    case CodeMissing = 'code_missing';

    /** The API refused the account itself (PARAMETER_INVALID); the flow ends. */
    case Rejected = 'rejected';

    /** The save may have been applied and a fresh read could not confirm it; check the account in Polkurier. */
    case Unknown = 'unknown';

    /** The flow is missing, expired or belongs to another account or number; start again. */
    case FlowInvalid = 'flow_invalid';

    /** Nothing was saved (failure before sending, configuration); the report carries the failure. */
    case Failed = 'failed';
}
