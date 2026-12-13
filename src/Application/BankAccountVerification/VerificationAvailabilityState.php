<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * What the plugin knows, without an API call, about the bank account verification of a channel (ADR-0021 W3).
 *
 * @internal
 */
enum VerificationAvailabilityState
{
    /** Polkurier reported the flag on. */
    case Enabled;

    /** Polkurier reported the flag off. */
    case Disabled;

    /** The flag was never read (or the memory expired). */
    case Unknown;

    /** The channel has no active profile. */
    case NotConfigured;

    /** Order submission is off, so the verification cannot be used. */
    case SubmissionDisabled;
}
