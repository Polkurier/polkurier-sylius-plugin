<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * What the admin's "check in Polkurier" action ended with (R6 S3, ADR-0013 D3, E2–E4).
 *
 * Every outcome but Refused recorded one `get_orders` attempt row. Only Reconciled changes the shipment
 * (to `created`); NotFound and FoundCancelled leave it `unknown` but may make a verified release possible;
 * Ambiguous blocks the release until a later check; Failed (including a profile that no longer matches the
 * recorded one, checked without an API call) says nothing about the order. Refused means nothing was called
 * or recorded (the reason is a ReconcileRefusal).
 *
 * @internal
 */
enum ReconcileOutcome: string
{
    case Reconciled = 'reconciled';
    case NotFound = 'not_found';
    case FoundCancelled = 'found_cancelled';
    case Ambiguous = 'ambiguous';
    case Failed = 'failed';
    case Refused = 'refused';
}
