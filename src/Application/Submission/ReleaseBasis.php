<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Why an admin was allowed to release an `unknown` attempt (R6 S3, decisions D16, E5, E6).
 *
 * Verified: a recent reconciliation found no order or only cancelled ones. Declared: no such check exists and
 * the admin declared that they checked the Polkurier panel. The value is the AttemptResult written on the
 * release row.
 *
 * @internal
 */
enum ReleaseBasis: string
{
    case Verified = 'released';
    case Declared = 'force_released';

    public function result(): AttemptResult
    {
        return AttemptResult::from($this->value);
    }
}
