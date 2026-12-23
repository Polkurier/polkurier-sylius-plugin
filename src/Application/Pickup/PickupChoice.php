<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

/**
 * The admin's pickup form as submitted (ADR-0011 P10), before ChoosePickupWindow checks it against the
 * fetched windows and stores it as a PickupOverride.
 *
 * @internal
 */
final class PickupChoice
{
    /**
     * @param bool|null   $noCourierOrder true = no courier, false = order one, null = the service's default
     * @param string|null $date           chosen day `Y-m-d`; null clears the choice
     * @param string|null $timeFrom       chosen window start `H:i`, null without hours
     * @param string|null $timeTo         chosen window end `H:i`, null without hours
     */
    public function __construct(
        public readonly ?bool $noCourierOrder = null,
        public readonly ?string $date = null,
        public readonly ?string $timeFrom = null,
        public readonly ?string $timeTo = null,
    ) {
    }
}
