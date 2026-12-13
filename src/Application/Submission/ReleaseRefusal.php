<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Why ReleaseShipment did not release (R6 S3). In every case nothing was recorded.
 *
 * @internal
 */
enum ReleaseRefusal: string
{
    /** The shipment is not `unknown` (nor a stale `submitting`) with the posted external_order_id. */
    case NotUnknown = 'not_unknown';

    /** Another create, check or release of the shipment holds the lock. */
    case Busy = 'busy';

    /** The last check was ambiguous: a new check must come first (E4). */
    case Blocked = 'blocked';

    /** The admin did not tick "I understand a duplicate order may be created". */
    case NotAcknowledged = 'not_acknowledged';

    /** No recent clean check, and the admin did not declare they verified the panel (E6). */
    case DeclarationMissing = 'declaration_missing';

    /** CARRIER_ERROR / ORDER_OUTCOME_UNKNOWN: the admin did not declare that the carrier was checked (ADR-0029, K4). */
    case CarrierDeclarationMissing = 'carrier_declaration_missing';

    /** The row changed between the read and the write. */
    case Conflict = 'conflict';
}
