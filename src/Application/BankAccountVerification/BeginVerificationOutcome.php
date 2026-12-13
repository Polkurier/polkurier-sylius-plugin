<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * How starting a payout account verification ended (ADR-0021 W3).
 *
 * @internal
 */
enum BeginVerificationOutcome: string
{
    /** The statement page can be shown; the report carries the new flow. */
    case Ready = 'ready';

    /**
     * The flow already in the session belongs to the same account, number and target: it continues with its token
     * and counters (fresh statement and book state); the report carries it.
     */
    case Resumed = 'resumed';

    /** The account book already holds the number as verified: nothing to do, create the order again. */
    case AlreadyVerified = 'already_verified';

    /** The server does not report the verification feature (before 1.18.0 or switched off). */
    case FeatureOff = 'feature_off';

    /** The latest attempt of the shipment is not a BANK_ACCOUNT_NOT_VERIFIED refusal. */
    case NoRefusal = 'no_refusal';

    /** The refusal came from another Polkurier account than the channel's active one. */
    case ProfileChanged = 'profile_changed';

    /** The channel profile is missing or unusable; the report carries the failure. */
    case Configuration = 'configuration';

    /** A read call failed; the report carries the failure. */
    case Failed = 'failed';
}
