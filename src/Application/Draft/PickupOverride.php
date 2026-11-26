<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * The admin's courier pickup choice stored with a draft (ADR-0011 P10).
 *
 * A chosen day (and window) is bound to the request it was fetched for by $fingerprint
 * (PickupFingerprint): when the service, the shipment type or a postcode changes, the draft ignores the
 * choice with `pickup: stale`. $noCourierOrder null follows the carrier list default.
 *
 * @internal
 */
final class PickupOverride
{
    /**
     * @param bool|null   $noCourierOrder true = no courier is ordered, false = order one, null = carrier list default
     * @param string|null $date           chosen day `Y-m-d`, null when none chosen
     * @param string|null $timeFrom       chosen window start `H:i`, null without hours
     * @param string|null $timeTo         chosen window end `H:i`, null without hours
     * @param string|null $fingerprint    PickupFingerprint of the request the day was chosen for; set whenever $date is
     */
    public function __construct(
        public readonly ?bool $noCourierOrder = null,
        public readonly ?string $date = null,
        public readonly ?string $timeFrom = null,
        public readonly ?string $timeTo = null,
        public readonly ?string $fingerprint = null,
    ) {
    }

    /** True when it overrides nothing; it is then not stored. */
    public function isEmpty(): bool
    {
        return null === $this->noCourierOrder && null === $this->date;
    }
}
