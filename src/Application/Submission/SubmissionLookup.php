<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * What the active `polkurier_shipment` row of a Sylius shipment is, beyond a draft (R6 S3, decision E10).
 *
 * Returned by ShipmentSubmissionStore::lookup(). `record` is the readable row past `draft`; `blocked` is true
 * when an active row past `draft` exists but cannot be read (unknown environment or state, e.g. a state added by
 * a later version). A blocked row still prevents a new claim, so the admin must see it as blocked, not as an
 * empty draft.
 *
 * @internal
 */
final class SubmissionLookup
{
    public function __construct(
        public readonly ?ShipmentRecord $record = null,
        public readonly bool $blocked = false,
    ) {
        if (null !== $record && $blocked) {
            throw new \InvalidArgumentException('A readable row is not blocked.');
        }
    }

    /** True when the shipment has no active row past `draft` (no row at all, or a draft). */
    public function isDraft(): bool
    {
        return null === $this->record && !$this->blocked;
    }
}
