<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * What CheckCancellation tells the admin presenter (R6b, G5): outcome, safe failure, environment and the effect on
 * the Sylius tracking code. Never carries API texts or recipient data.
 *
 * @internal
 */
final class CancellationCheckReport
{
    /**
     * @param CancellationCheckOutcome      $outcome       what the check found
     * @param string                        $correlationId correlation id of the check
     * @param CancellationCheckRefusal|null $refusal       set for Refused only, and always then
     * @param AttemptFailure|null           $failure       set for Failed only, and always then
     * @param ApiEnvironment|null           $environment   environment recorded on the shipment, when known
     * @param bool                          $simulated     whether the mock transport answered
     * @param string|null                   $orderNumber   number of the order checked, when known
     * @param TrackingClear|null            $tracking      effect on `sylius_shipment.tracking` (Cancelled only, null when not attempted)
     * @param bool                          $detached      whether the order checked was a detached one (ADR-0024)
     *
     * @throws \InvalidArgumentException when the fields do not fit the outcome
     */
    public function __construct(
        public readonly CancellationCheckOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?CancellationCheckRefusal $refusal = null,
        public readonly ?AttemptFailure $failure = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
        public readonly ?string $orderNumber = null,
        public readonly ?TrackingClear $tracking = null,
        public readonly bool $detached = false,
    ) {
        if ((CancellationCheckOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused check carries a refusal reason, and it always does.');
        }
        if ((CancellationCheckOutcome::Failed === $outcome) !== (null !== $failure)) {
            throw new \InvalidArgumentException('Only a failed check carries a failure, and it always does.');
        }
        if (null !== $tracking && CancellationCheckOutcome::Cancelled !== $outcome) {
            throw new \InvalidArgumentException('Only a cancelled order clears the tracking code.');
        }
    }

    /** A refusal before anything was called or recorded. */
    public static function refused(CancellationCheckRefusal $refusal, string $correlationId, ?ApiEnvironment $environment = null): self
    {
        return new self(CancellationCheckOutcome::Refused, $correlationId, $refusal, environment: $environment);
    }
}
