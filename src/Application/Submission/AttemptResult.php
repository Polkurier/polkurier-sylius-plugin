<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Outcome of one recorded attempt in `polkurier_shipment_attempt` (R6).
 *
 * For `create_order` rows: Pending is written before the request is sent; every other value is written once
 * the outcome is known. Only NotSent and Rejected prove that no order exists for the attempt (nothing left the
 * plugin, or the service answered VALIDATION_ERROR); Unknown means the order may exist and blocks a new attempt
 * until it is reconciled (Reconciled) or released by an admin (Released). `get_orders` rows (S3) carry
 * Reconciled, NotFound, FoundCancelled, Ambiguous or Failed; `release` rows carry Released or ForceReleased.
 *
 * R6b: `cancel_order` rows carry Pending, then Cancelled, NotSent, Rejected or Unknown; a `get_orders` check of an
 * unknown cancellation carries FoundCancelled, StillActive, NotFound, Ambiguous or Failed; `resolve` rows carry
 * Cancelled or StillActive.
 *
 * R7: `get_label` rows carry Fetched, Unavailable, UnsupportedFormat or Failed (ADR-0015 Q6). The column is
 * `string(16)`, so every value stays within 16 characters.
 *
 * ADR-0021 W3: `verify_bank_account` rows carry Verified, Rejected, NotSent or Unknown.
 *
 * R8: `status_sync` rows carry Refreshed, NotFound, Ambiguous (a row of another order number) or Failed (ADR-0016 Q6).
 *
 * ADR-0024: `detach` rows carry Detached.
 *
 * @internal
 */
enum AttemptResult: string
{
    case Pending = 'pending';
    case Created = 'created';
    case NotSent = 'not_sent';
    case Rejected = 'rejected';
    case Unknown = 'unknown';
    case Released = 'released';
    case Reconciled = 'reconciled';

    /** get_orders found no order for the pair (proves nothing, ADR-0011). */
    case NotFound = 'not_found';

    /** get_orders found only cancelled orders. */
    case FoundCancelled = 'found_cancelled';

    /** get_orders found more than one active order, a truncated page or a mismatching one. */
    case Ambiguous = 'ambiguous';

    /** The get_orders check failed or was refused before the call. */
    case Failed = 'failed';

    /** Released on the admin's declaration, without a verifying check (E6). */
    case ForceReleased = 'force_released';

    /** The order is cancelled in Polkurier (R6b): answered by cancel_order or declared by the admin. */
    case Cancelled = 'cancelled';

    /** The order is still active in Polkurier after a cancellation attempt (R6b): found by get_orders or declared. */
    case StillActive = 'still_active';

    /** get_label returned a PDF that was handed to the admin (R7). */
    case Fetched = 'fetched';

    /** get_label was refused by the service: the label is not ready, the order is cancelled or unknown (R7). */
    case Unavailable = 'unavailable';

    /** get_label returned a label in another format than PDF, which the plugin refuses (R7, ADR-0015 Q2). */
    case UnsupportedFormat = 'unsupported';

    /** A manual status refresh read the order's status (R8). */
    case Refreshed = 'refreshed';

    /** save_bank_account answered the payout account as verified (ADR-0021 W3). */
    case Verified = 'verified';

    /** The created order was detached from the shipment's slot to make room for an additional order (ADR-0024). */
    case Detached = 'detached';
}
