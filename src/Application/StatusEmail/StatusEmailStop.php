<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\StatusEmail;

/**
 * Why a run of the customer status e-mails ended (ADR-0027 K11), printed by the sync command and logged.
 *
 * @internal
 */
enum StatusEmailStop: string
{
    /** Every due e-mail was handled. */
    case Finished = 'finished';

    /** Nothing was sent: --dry-run only counted the due e-mails. */
    case DryRun = 'dry_run';

    /** The shop disabled the `polkurier_shipment_status` e-mail in `sylius_mailer`; nothing was claimed. */
    case MailerDisabled = 'mailer_disabled';

    /** Another run holds the e-mail lock. */
    case AlreadyRunning = 'already_running';

    /** The batch limit was reached; the rest waits for the next run. */
    case BatchLimit = 'batch_limit';

    /** The time limit was reached; the rest waits for the next run. */
    case TimeLimit = 'time_limit';

    /** StatusEmailPolicy::MAX_CONSECUTIVE_FAILURES sends failed in a row; the mailer is probably down. */
    case ConsecutiveFailures = 'consecutive_failures';

    /** The log could not be read or written, or the run lock could not be taken because its store is unavailable. */
    case StoreFailure = 'store_failure';
}
