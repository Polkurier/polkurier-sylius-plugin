<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

/**
 * Why FetchLabelBundle refused the combined label as a whole (ADR-0028 K14, invariants 5 and 6).
 *
 * Every refusal except Conflict comes before any call or audit row; the report names the shipments at fault where
 * there are any.
 *
 * @internal
 */
enum LabelBundleRefusal: string
{
    /** Nothing was selected. */
    case Empty = 'empty';

    /** More orders than `bulk.max_shipments` were selected. */
    case TooMany = 'too_many';

    /** The same order was selected twice. */
    case Duplicate = 'duplicate';

    /** Another label request holds the label lock of one of the shipments. */
    case Busy = 'busy';

    /**
     * At least one order is not a live `created` order with an order number and a waybill, or the service reports
     * it cancelled (status `A`); the plugin never drops it silently from the bundle.
     */
    case NotEligible = 'not_eligible';

    /** The orders belong to more than one Polkurier account (or environment, or host): one call serves one account. */
    case MixedAccounts = 'mixed_accounts';

    /** An order vanished from its shipment before the call could be recorded; the file is not handed out. */
    case Conflict = 'conflict';
}
