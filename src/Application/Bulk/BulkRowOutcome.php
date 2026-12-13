<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

/**
 * What happened to one shipment of a bulk run (ADR-0028 K4, K10).
 *
 * Only Created and Unknown mean that a Polkurier order exists or may exist; every other case proves that no order
 * was created for the row in this run, so the admin may send it again (singly or with "send the rest").
 *
 * @internal
 */
enum BulkRowOutcome: string
{
    /** The Polkurier order was created. */
    case Created = 'created';

    /** The row was refused by a guard, rejected by the service or not sent; the run went on. */
    case Skipped = 'skipped';

    /** The order may exist; the row is blocked until reconciliation and the run stopped. */
    case Unknown = 'unknown';

    /** The row was not started: the time budget ran out or the run stopped earlier. */
    case NotStarted = 'not_started';

    /** The row was not sent because an earlier row failed on the account or configuration of its channel. */
    case ChannelBenched = 'channel_benched';

    /** The cash on delivery row was not sent because an earlier row of its channel got the bank-account refusal 35/36. */
    case CodBenched = 'cod_benched';

    /** The row was not sent because an earlier row of its channel got the refusal 45: the account cannot use this carrier service. */
    case ServiceBenched = 'service_benched';
}
