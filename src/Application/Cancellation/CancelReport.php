<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * What CancelShipment tells the admin presenter (R6b): outcome, safe failure, environment and the effect on the
 * Sylius tracking code. Never carries API texts or recipient data.
 *
 * @internal
 */
final class CancelReport
{
    /**
     * @param CancelOutcome       $outcome       what happened
     * @param string              $correlationId correlation id of the action, shown on failures
     * @param CancelRefusal|null  $refusal       set for Refused only, and always then
     * @param AttemptFailure|null $failure       set for NotSent, Rejected and Unknown, and always then
     * @param ApiEnvironment|null $environment   environment recorded on the shipment, when known
     * @param bool                $simulated     whether the mock transport answered
     * @param string|null         $orderNumber   number of the order the action was about, when known
     * @param TrackingClear|null  $tracking      effect on `sylius_shipment.tracking` (Cancelled only; null when not attempted: simulated, no waybill, failed write)
     * @param bool                $detached      whether the order was a detached one (ADR-0024), so the shipment's draft and other orders are untouched
     *
     * @throws \InvalidArgumentException when the fields do not fit the outcome
     */
    public function __construct(
        public readonly CancelOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?CancelRefusal $refusal = null,
        public readonly ?AttemptFailure $failure = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
        public readonly ?string $orderNumber = null,
        public readonly ?TrackingClear $tracking = null,
        public readonly bool $detached = false,
    ) {
        if ((CancelOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused cancellation carries a refusal reason, and it always does.');
        }
        $failed = \in_array($outcome, [CancelOutcome::NotSent, CancelOutcome::Rejected, CancelOutcome::Unknown], true);
        if ($failed !== (null !== $failure)) {
            throw new \InvalidArgumentException('Only a failed cancellation carries a failure, and it always does.');
        }
        if (null !== $tracking && CancelOutcome::Cancelled !== $outcome) {
            throw new \InvalidArgumentException('Only a cancelled order clears the tracking code.');
        }
    }

    /** A refusal before anything was recorded or sent. */
    public static function refused(CancelRefusal $refusal, string $correlationId, ?ApiEnvironment $environment = null, ?string $orderNumber = null): self
    {
        return new self(CancelOutcome::Refused, $correlationId, $refusal, environment: $environment, orderNumber: $orderNumber);
    }
}
