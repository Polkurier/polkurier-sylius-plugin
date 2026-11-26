<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Port\PickupWindows;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupDay;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupWindowsResult;
use Polkurier\SyliusPlugin\Application\Port\Result\TimeWindow;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Clock\ClockInterface;

/**
 * PickupWindows of the default `mock` transport: a deterministic calendar without any network traffic.
 *
 * Offers the next DAYS working days (Monday to Friday) starting tomorrow in Europe/Warsaw, taken from the
 * injected clock. Services in WINDOW_SERVICES get two windows a day, every other service a date only, so a
 * fresh installation can show both kinds of answer. Results are flagged `simulated` and do not depend on
 * the profile or the query's postcodes, because the mock has no accounts.
 *
 * @internal
 */
final class MockPickupWindows implements PickupWindows
{
    public const DAYS = 5;

    /** Services the mock lets choose an hour window for. */
    public const WINDOW_SERVICES = ['DPD', 'UPS'];

    private const WINDOWS = [['09:00', '12:00'], ['12:00', '16:00']];

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function list(ApiProfile $profile, PickupWindowQuery $query): PickupWindowsResult
    {
        $windows = in_array($query->serviceCode, self::WINDOW_SERVICES, true)
            ? array_map(static fn (array $pair): TimeWindow => new TimeWindow($pair[0], $pair[1]), self::WINDOWS)
            : [];

        $day = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Warsaw'))->setTime(0, 0);
        $days = [];
        while (count($days) < self::DAYS) {
            $day = $day->modify('+1 day');
            if ((int) $day->format('N') <= 5) {
                $days[] = new PickupDay($day->format('Y-m-d'), $windows);
            }
        }

        return new PickupWindowsResult($days, true);
    }
}
