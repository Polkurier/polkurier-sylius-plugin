<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * One day a courier can collect the parcel (`get_courier_pickup_time` entry) with its windows; services
 * that take only a date report no windows.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class PickupDay
{
    public const DATE_PATTERN = '/^\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])\z/';

    /** @var list<TimeWindow> */
    public readonly array $windows;

    /**
     * @param string           $date    day `Y-m-d`
     * @param list<TimeWindow> $windows windows of the day, possibly none
     *
     * @throws \InvalidArgumentException when the date is not `Y-m-d` or a window is not a TimeWindow
     */
    public function __construct(
        public readonly string $date,
        array $windows = [],
    ) {
        if (1 !== preg_match(self::DATE_PATTERN, $date)) {
            throw new \InvalidArgumentException('A pickup day needs a Y-m-d date.');
        }
        foreach ($windows as $window) {
            if (!$window instanceof TimeWindow) {
                throw new \InvalidArgumentException('Pickup windows must be TimeWindow objects.');
            }
        }
        $this->windows = array_values($windows);
    }

    /** Whether the day offers exactly this window. */
    public function hasWindow(string $from, string $to): bool
    {
        foreach ($this->windows as $window) {
            if ($window->from === $from && $window->to === $to) {
                return true;
            }
        }

        return false;
    }
}
