<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * One courier pickup window of a day (`time[].timefrom` / `timeto`), Europe/Warsaw local time.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class TimeWindow
{
    public const TIME_PATTERN = '/^(?:[01]\d|2[0-3]):[0-5]\d\z/';

    /**
     * @param string $from window start `H:i`
     * @param string $to   window end `H:i`, later than the start
     *
     * @throws \InvalidArgumentException when a time is not `H:i` or the window is empty or reversed
     */
    public function __construct(
        public readonly string $from,
        public readonly string $to,
    ) {
        if (1 !== preg_match(self::TIME_PATTERN, $from) || 1 !== preg_match(self::TIME_PATTERN, $to) || $from >= $to) {
            throw new \InvalidArgumentException('A pickup window needs two H:i times, the start before the end.');
        }
    }
}
