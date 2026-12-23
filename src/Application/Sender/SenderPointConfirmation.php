<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Sender;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupOutcome;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Outcome of confirming a channel sender's drop-off point with `get_courier_point` (ADR-0011 P10).
 *
 * $outcome is null when the call failed; $errorCategory and the correlation id then explain why. A found point
 * counts as confirmed only when it also accepts parcels from senders (`send`, ADR-0037). Holds no personal data:
 * the point name is a public label of a carrier point.
 *
 * @internal
 */
final class SenderPointConfirmation
{
    /**
     * @param PickupPointLookupOutcome|null $outcome       Found, NotFound or Rejected; null when the call failed
     * @param string|null                   $pointName     display name of the found point, null otherwise
     * @param bool                          $simulated     whether the mock transport answered
     * @param string                        $correlationId id of the log entry of this attempt
     * @param ApiErrorCategory|null         $errorCategory set only when the call failed
     * @param ApiEnvironment|null           $environment   environment the directory was asked in; null when it was not asked
     * @param bool                          $acceptsParcels whether the found point accepts parcels from senders; false otherwise
     *
     * @throws \InvalidArgumentException when the fields do not match the outcome
     */
    public function __construct(
        public readonly ?PickupPointLookupOutcome $outcome,
        public readonly ?string $pointName,
        public readonly bool $simulated,
        public readonly string $correlationId,
        public readonly ?ApiErrorCategory $errorCategory = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $acceptsParcels = false,
    ) {
        if ((null === $outcome) !== (null !== $errorCategory)) {
            throw new \InvalidArgumentException('A confirmation either has an outcome or an error category.');
        }
        if ((PickupPointLookupOutcome::Found === $outcome) !== (null !== $pointName)) {
            throw new \InvalidArgumentException('Only a found point carries a name, and it always does.');
        }
    }

    /**
     * Whether the point exists in the network and a sender may drop parcels off there.
     */
    public function isConfirmed(): bool
    {
        return PickupPointLookupOutcome::Found === $this->outcome && $this->acceptsParcels;
    }

    /**
     * Whether the point exists but takes no parcels from senders (only collection), so it cannot be a drop-off point.
     */
    public function isCollectionOnly(): bool
    {
        return PickupPointLookupOutcome::Found === $this->outcome && !$this->acceptsParcels;
    }
}
