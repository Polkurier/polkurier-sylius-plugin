<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * The courier pickup part of a shipment request (`create_order.pickup`, ADR-0011 P10).
 *
 * Either the merchant skips ordering a courier (`nocourierorder`) or the request names a pickup day and,
 * when the service needs them, the hours of one window returned by `get_courier_pickup_time`. Values are
 * kept in their wire form (date `Y-m-d`, times `H:i`, Europe/Warsaw local time) and checked by
 * ShipmentRequestValidator; this class only carries them. No personal data.
 *
 * @internal
 */
final class Pickup
{
    /**
     * @param string|null $date           pickup day `Y-m-d`; null when not chosen or not ordering a courier
     * @param string|null $timeFrom       window start `H:i`; null when the service needs no hours
     * @param string|null $timeTo         window end `H:i`; null when the service needs no hours
     * @param bool        $noCourierOrder true when no courier is ordered; date and hours are then not sent
     */
    public function __construct(
        public readonly ?string $date = null,
        public readonly ?string $timeFrom = null,
        public readonly ?string $timeTo = null,
        public readonly bool $noCourierOrder = false,
    ) {
    }

    /** Skip ordering a courier: the parcel is dropped off or the courier is called by phone. */
    public static function withoutCourier(): self
    {
        return new self(noCourierOrder: true);
    }

    /** Whether a pickup day (and possibly hours) is part of the request. */
    public function hasDate(): bool
    {
        return !$this->noCourierOrder && null !== $this->date;
    }

    public function hasHours(): bool
    {
        return !$this->noCourierOrder && null !== $this->timeFrom && null !== $this->timeTo;
    }
}
