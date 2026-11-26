<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * When the automatic status check looks at a created order again (ADR-0016 Q4, Q14 and "Korekty po S0").
 *
 * Pure rules, no I/O: the use cases compute the next check time with it and hand it to ShipmentStatusStore.
 * - the first check is 15 minutes after the order was created;
 * - then never more often than every hour: hourly up to 3 days of age, every 3 hours up to 10 days, every 12 hours
 *   after that, every 6 hours while the status is `Z` or `W`;
 * - checks stop at `A`, at 45 days of age, and after `D` once two more readings (24 h and 72 h after the first `D`)
 *   still say `D`; any other status after `D` brings the usual table back;
 * - a failed check backs off exponentially from 1 hour up to 24 hours and stops after 10 failures in a row.
 * The manual refresh is not bound by these rules.
 *
 * @internal
 */
final class StatusPollingPolicy
{
    public const FIRST_CHECK_AFTER_SECONDS = 900;

    public const MIN_INTERVAL_SECONDS = 3600;

    public const MAX_AGE_DAYS = 45;

    public const MAX_FAILURES = 10;

    public const MAX_BACKOFF_SECONDS = 86400;

    /** Readings after the first `D`, in seconds after it. */
    public const DELIVERED_RECHECKS_SECONDS = [86400, 259200];

    private const HOUR = 3600;

    private const DAY = 86400;

    /**
     * The first automatic check of an order created at $createdAt.
     */
    public static function firstCheckAt(\DateTimeImmutable $createdAt): \DateTimeImmutable
    {
        return self::after($createdAt, self::FIRST_CHECK_AFTER_SECONDS);
    }

    /**
     * The next automatic check after a successful reading.
     *
     * @param StatusObservation      $observation the reading just made
     * @param ShipmentStatusSnapshot $previous    what was stored before it (its code and changedAt tell how long `D` lasts)
     * @param \DateTimeImmutable     $createdAt   when the order was created, the base of its age
     *
     * @return \DateTimeImmutable|null null when the automatic checks stop
     */
    public function nextCheckAfter(StatusObservation $observation, ShipmentStatusSnapshot $previous, \DateTimeImmutable $createdAt): ?\DateTimeImmutable
    {
        $status = $observation->status();
        $at = $observation->observedAt;
        if ($status->isFinal() || $this->isTooOld($at, $createdAt)) {
            return null;
        }

        if (PolkurierOrderStatus::Delivered === $status) {
            $since = PolkurierOrderStatus::Delivered === $previous->status() && null !== $previous->changedAt ? $previous->changedAt : $at;
            $elapsed = $at->getTimestamp() - $since->getTimestamp();
            foreach (self::DELIVERED_RECHECKS_SECONDS as $offset) {
                if ($elapsed < $offset) {
                    return self::after($at, max($since->getTimestamp() + $offset - $at->getTimestamp(), self::MIN_INTERVAL_SECONDS));
                }
            }

            return null;
        }

        return self::after($at, $this->interval($status, $at, $createdAt));
    }

    /**
     * The next automatic check after a failed one.
     *
     * @param int                $failures  failures in a row, including this one
     * @param \DateTimeImmutable $at        when the check failed
     * @param \DateTimeImmutable $createdAt when the order was created
     * @param PolkurierOrderStatus $status  the last status read successfully
     *
     * @return \DateTimeImmutable|null null when the automatic checks give up
     */
    public function nextCheckAfterFailure(int $failures, \DateTimeImmutable $at, \DateTimeImmutable $createdAt, PolkurierOrderStatus $status = PolkurierOrderStatus::Unknown): ?\DateTimeImmutable
    {
        if ($failures >= self::MAX_FAILURES || $this->isTooOld($at, $createdAt)) {
            return null;
        }

        $backoff = min(self::MAX_BACKOFF_SECONDS, self::HOUR * 2 ** max(0, $failures - 1));

        return self::after($at, max($backoff, $this->interval($status, $at, $createdAt)));
    }

    private function interval(PolkurierOrderStatus $status, \DateTimeImmutable $at, \DateTimeImmutable $createdAt): int
    {
        if (PolkurierOrderStatus::Returned === $status || PolkurierOrderStatus::Exception === $status) {
            return 6 * self::HOUR;
        }

        $age = $at->getTimestamp() - $createdAt->getTimestamp();

        return match (true) {
            $age < 3 * self::DAY => self::HOUR,
            $age < 10 * self::DAY => 3 * self::HOUR,
            default => 12 * self::HOUR,
        };
    }

    private function isTooOld(\DateTimeImmutable $at, \DateTimeImmutable $createdAt): bool
    {
        return $at->getTimestamp() - $createdAt->getTimestamp() >= self::MAX_AGE_DAYS * self::DAY;
    }

    private static function after(\DateTimeImmutable $at, int $seconds): \DateTimeImmutable
    {
        return $at->modify(sprintf('+%d seconds', $seconds));
    }
}
