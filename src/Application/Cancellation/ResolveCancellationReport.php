<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;

/**
 * What ResolveCancellation tells the admin presenter (R6b, G7).
 *
 * @internal
 */
final class ResolveCancellationReport
{
    /**
     * @param ResolveCancellationOutcome      $outcome       what was recorded
     * @param string                          $correlationId correlation id of the resolution
     * @param ResolveCancellationRefusal|null $refusal       set for Refused only, and always then
     * @param string|null                     $orderNumber   number of the order resolved, when known
     * @param TrackingClear|null              $tracking      effect on `sylius_shipment.tracking` (Cancelled only, null when not attempted)
     *
     * @throws \InvalidArgumentException when the fields do not fit the outcome
     */
    public function __construct(
        public readonly ResolveCancellationOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?ResolveCancellationRefusal $refusal = null,
        public readonly ?string $orderNumber = null,
        public readonly ?TrackingClear $tracking = null,
    ) {
        if ((ResolveCancellationOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused resolution carries a refusal reason, and it always does.');
        }
        if (null !== $tracking && ResolveCancellationOutcome::Cancelled !== $outcome) {
            throw new \InvalidArgumentException('Only a cancelled order clears the tracking code.');
        }
    }

    /** A refusal before anything was recorded. */
    public static function refused(ResolveCancellationRefusal $refusal, string $correlationId, ?string $orderNumber = null): self
    {
        return new self(ResolveCancellationOutcome::Refused, $correlationId, $refusal, $orderNumber);
    }
}
