<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * The shipment could not be claimed or settled because another request changed it first (R6).
 *
 * Raised by ShipmentSubmissionStore when the atomic SQL condition (state, version, unique active row,
 * attempt id) matched no row. The message never carries shipment data.
 *
 * @internal
 */
final class SubmissionConflictException extends \RuntimeException
{
}
