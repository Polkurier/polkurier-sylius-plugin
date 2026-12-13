<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\RefusalScope;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentOutcome;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentRefusal;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentReport;

/**
 * Error policy of a bulk run (ADR-0028 K10, invariant 4): what one row's CreateShipmentReport means for the rows after it.
 *
 * A pure classification used by BulkCreateShipments after every CreateShipment call. A row's own problem (a guard
 * refusal, a validation or business rejection) lets the run go on; a failure of the account or configuration of a
 * channel benches that channel only, so other channels keep going; the bank-account refusals 35/36 bench the cash on
 * delivery rows of the channel; a recognised refusal (ADR-0029) follows its scope: an order-level one goes on, an
 * account-level one (44) benches the channel, a carrier unavailable for the account (45) benches that service only; anything that points at the host (an uncertain outcome, timeout, 5xx, 429, a local
 * refusal of the host guard) or the submission switch stops the whole run.
 *
 * @internal
 */
enum BulkRunPolicy
{
    /** The run goes on with the next row. */
    case Continue;

    /** No further row is started. */
    case StopRun;

    /** Later rows of the same channel are not sent. */
    case BenchChannel;

    /** Later cash on delivery rows of the same channel are not sent. */
    case BenchCodInChannel;

    /** Later rows of the same channel that use the same carrier service are not sent (CARRIER_UNAVAILABLE, 45). */
    case BenchServiceInChannel;

    /** Bank-account refusals of API 1.18.0 (ADR-0021): the channel cannot send cash on delivery until it is fixed. */
    public const BANK_ACCOUNT_ERROR_CODES = ['BANK_ACCOUNT_NOT_VERIFIED', 'BANK_ACCOUNT_REQUIRED'];

    /**
     * Decides how the run continues after one row.
     *
     * @param CreateShipmentReport $report what CreateShipment ended with for the row
     *
     * @return self the decision for the rest of the run
     */
    public static function classify(CreateShipmentReport $report): self
    {
        return match ($report->outcome) {
            CreateShipmentOutcome::Created => self::Continue,
            CreateShipmentOutcome::Unknown => self::StopRun,
            CreateShipmentOutcome::NotSent, CreateShipmentOutcome::Rejected => self::ofFailure($report->failure),
            CreateShipmentOutcome::Refused => self::ofRefusal($report->refusal, $report->failure),
        };
    }

    private static function ofRefusal(?CreateShipmentRefusal $refusal, ?AttemptFailure $failure): self
    {
        return match ($refusal) {
            CreateShipmentRefusal::Disabled => self::StopRun,
            CreateShipmentRefusal::Configuration => self::BenchChannel,
            CreateShipmentRefusal::PickupCheckFailed => self::ofFailure($failure),
            default => self::Continue,
        };
    }

    private static function ofFailure(?AttemptFailure $failure): self
    {
        // CreateShipmentReport guarantees a failure here; a missing one is treated as the most cautious case.
        if (null === $failure) {
            return self::StopRun;
        }

        // ADR-0029: a recognised refusal proves nothing was created; its scope decides what the later rows do.
        if (null !== $failure->refusalReason) {
            return match ($failure->refusalReason->scope()) {
                RefusalScope::Order => self::Continue,
                RefusalScope::Account => self::BenchChannel,
                RefusalScope::AccountCarrier => self::BenchServiceInChannel,
            };
        }

        return match ($failure->category) {
            ApiErrorCategory::Validation => self::Continue,
            ApiErrorCategory::Business => \in_array($failure->apiErrorCode, self::BANK_ACCOUNT_ERROR_CODES, true) ? self::BenchCodInChannel : self::Continue,
            ApiErrorCategory::Authentication, ApiErrorCategory::Configuration => self::BenchChannel,
            ApiErrorCategory::RateLimited, ApiErrorCategory::Unavailable, ApiErrorCategory::Transport, ApiErrorCategory::Unknown => self::StopRun,
        };
    }
}
