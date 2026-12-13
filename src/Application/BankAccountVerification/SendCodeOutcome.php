<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * How sending (or sending again) the two-factor code ended (ADR-0021 W3).
 *
 * @internal
 */
enum SendCodeOutcome: string
{
    /** A new token was registered and its code sent. */
    case Sent = 'sent';

    /** The open token's code was sent again. */
    case Resent = 'resent';

    /** A token is already live: no new SMS, the code page is shown again. */
    case AlreadySent = 'already_sent';

    /** The admin did not tick the statement; nothing was sent. */
    case NotAccepted = 'not_accepted';

    /** A resend was asked for before the 60 s interval passed. */
    case TooSoon = 'too_soon';

    /** The flow used up its registrations or resends; start again later. */
    case LimitReached = 'limit_reached';

    /** Another request of the same account is sending right now. */
    case Busy = 'busy';

    /** The flow is missing, expired or belongs to another account or number; start again. */
    case FlowInvalid = 'flow_invalid';

    /** The API refused to send a code (no phone, too many tokens, SMS temporarily unavailable). */
    case Refused = 'refused';

    /** The call failed otherwise; the report carries the failure. */
    case Failed = 'failed';
}
