<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Courier pickup days and windows returned by `get_courier_pickup_time` for one query (ADR-0011 P10),
 * in API order. Entries the adapter could not read are dropped and counted, never guessed. Plain data:
 * it round-trips through toArray()/fromArray() for the local cache.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class PickupWindowsResult
{
    /** @var list<PickupDay> */
    public readonly array $days;

    /**
     * @param list<PickupDay> $days            readable days, possibly none
     * @param bool            $simulated       whether the mock transport produced the result
     * @param int             $rejectedEntries entries dropped because they were unreadable
     */
    public function __construct(
        array $days,
        public readonly bool $simulated = false,
        public readonly int $rejectedEntries = 0,
    ) {
        foreach ($days as $day) {
            if (!$day instanceof PickupDay) {
                throw new \InvalidArgumentException('Pickup days must be PickupDay objects.');
            }
        }
        $this->days = array_values($days);
    }

    /** The day with this date, or null when it is not offered. */
    public function find(string $date): ?PickupDay
    {
        foreach ($this->days as $day) {
            if ($day->date === $date) {
                return $day;
            }
        }

        return null;
    }

    /** Whether the date (and, when given, the window) is one the API offered. */
    public function offers(string $date, ?string $from = null, ?string $to = null): bool
    {
        $day = $this->find($date);
        if (null === $day) {
            return false;
        }

        return null === $from && null === $to ? true : (null !== $from && null !== $to && $day->hasWindow($from, $to));
    }

    /**
     * @return array{days: list<array{date: string, windows: list<array{from: string, to: string}>}>, simulated: bool, rejected: int}
     */
    public function toArray(): array
    {
        return [
            'days' => array_map(static fn (PickupDay $day): array => [
                'date' => $day->date,
                'windows' => array_map(static fn (TimeWindow $window): array => ['from' => $window->from, 'to' => $window->to], $day->windows),
            ], $this->days),
            'simulated' => $this->simulated,
            'rejected' => $this->rejectedEntries,
        ];
    }

    /**
     * Rebuilds a result from toArray() output.
     *
     * @throws \InvalidArgumentException when the array was not written by toArray()
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || !is_array($data['days'] ?? null) || !is_bool($data['simulated'] ?? null) || !is_int($data['rejected'] ?? null)) {
            throw new \InvalidArgumentException('Not a stored pickup windows result.');
        }
        $days = [];
        foreach ($data['days'] as $day) {
            if (!is_array($day) || !is_string($day['date'] ?? null) || !is_array($day['windows'] ?? null)) {
                throw new \InvalidArgumentException('Not a stored pickup windows result.');
            }
            $windows = [];
            foreach ($day['windows'] as $window) {
                if (!is_array($window) || !is_string($window['from'] ?? null) || !is_string($window['to'] ?? null)) {
                    throw new \InvalidArgumentException('Not a stored pickup windows result.');
                }
                $windows[] = new TimeWindow($window['from'], $window['to']);
            }
            $days[] = new PickupDay($day['date'], $windows);
        }

        return new self($days, $data['simulated'], $data['rejected']);
    }
}
