<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * Outcome of one manual status refresh of a created Polkurier order (R8, RefreshShipmentStatus).
 *
 * @internal
 */
enum StatusRefreshOutcome: string
{
    /** get_orders returned the order; its status is stored (changed or not). */
    case Refreshed = 'refreshed';

    /** get_orders returned no row for the order's external_* pair; recorded as a failed check. */
    case NotFound = 'not_found';

    /** get_orders returned only rows of another order number, or several rows of this one; recorded as a failed check. */
    case OrderMismatch = 'order_mismatch';

    /** The call failed or the recorded profile no longer matches; recorded as a failed check. */
    case Failed = 'failed';

    /** Refused before calling or recording anything; see StatusRefreshRefusal. */
    case Refused = 'refused';
}
