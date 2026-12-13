<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\StatusEmail;

/**
 * State of one entry of the customer status e-mail log (ADR-0027 K15): one row per pair of Polkurier order and status.
 *
 * Shared by the use case, the store port and the admin's "customer notified" line. The value is stored in
 * `polkurier_status_email.state`.
 *
 * @internal
 */
enum StatusEmailState: string
{
    /** Claimed and handed to the mailer; a row left in this state means the process died before the outcome (K11). */
    case Sending = 'sending';

    case Sent = 'sent';

    /** The mailer or the template failed; due again until StatusEmailPolicy::MAX_ATTEMPTS attempts were made. */
    case Failed = 'failed';

    /** Nothing to send to: the order has no customer e-mail or is gone; never retried. */
    case Skipped = 'skipped';
}
