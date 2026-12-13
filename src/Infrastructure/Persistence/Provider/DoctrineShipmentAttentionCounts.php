<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Health\AttentionCounters;
use Polkurier\SyliusPlugin\Application\Port\ShipmentAttentionCounts;
use Polkurier\SyliusPlugin\Application\Status\StatusPollingPolicy;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * ShipmentAttentionCounts over `polkurier_shipment` (R9 S4, ADR-0018 "Dostęp do danych").
 *
 * Infrastructure adapter on the DBAL connection: one SELECT with conditional sums, grouped by the channel (through
 * the Sylius order of the shipment, as the due-status query does) and the environment, over the live rows: the active
 * row of each shipment and its detached orders (ADR-0024), which are inactive rows in `created`, `cancelling` or
 * `cancel_unknown`. No active-marker condition is needed: an inactive history row is `cancelled` and matches no
 * counter. The state column is indexed; the `created` rows are narrowed to those that match a counter before grouping.
 * Reads only. Thresholds are constructor parameters: a `submitting` row is stuck after $stuckAfterSeconds (default
 * ShipmentRecord::STALE_AFTER_SECONDS, the age at which the plugin itself treats it as `unknown`), a status check is
 * overdue after $overdueGraceSeconds past its due time (default StatusSyncHealthCheck::STALE_AFTER_SECONDS, the time
 * after which the cron itself counts as not running). Overdue checks count the rows of the active transport only
 * ($simulated), the rows the status sync cron handles, so they match the status_sync.backlog check; the rows of the
 * other transport are never checked and would stay overdue for good. The other counters cover both transports: they
 * describe the state of a row regardless of the cron. Dates are compared in the application's time zone.
 *
 * @internal
 */
final class DoctrineShipmentAttentionCounts implements ShipmentAttentionCounts
{
    private const TABLE = 'polkurier_shipment';

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param bool $simulated true when the mock transport is active: overdue checks are counted for the rows of the
     *                        active transport only, the rows the status sync cron handles
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly bool $simulated,
        private readonly int $stuckAfterSeconds = ShipmentRecord::STALE_AFTER_SECONDS,
        private readonly int $overdueGraceSeconds = StatusSyncHealthCheck::STALE_AFTER_SECONDS,
    ) {
    }

    public function countNeedingAttention(\DateTimeImmutable $now, ?string $channelCode = null): array
    {
        $created = PolkurierShipmentInterface::STATE_CREATED;
        $sql = 'SELECT c.code AS channel_code, p.environment,'
            . ' SUM(p.state = :unknown) AS unknown_count,'
            . ' SUM(p.state = :cancel_unknown) AS cancel_unknown_count,'
            . ' SUM(p.state = :submitting AND p.submitted_at <= :stuck_before) AS stuck_count,'
            . ' SUM(p.state = :created AND p.polkurier_status_code = :cancelled) AS cancelled_count,'
            . ' SUM(p.state = :created AND p.status_failures >= :max_failures) AS failed_count,'
            . ' SUM(p.state = :created AND p.simulated = :simulated AND p.status_next_check_at < :overdue_before) AS overdue_count'
            . ' FROM ' . self::TABLE . ' p'
            . ' INNER JOIN sylius_shipment s ON s.id = p.shipment_id'
            . ' INNER JOIN sylius_order o ON o.id = s.order_id'
            . ' INNER JOIN sylius_channel c ON c.id = o.channel_id'
            . ' WHERE p.environment IS NOT NULL AND ('
            . 'p.state IN (:unknown, :cancel_unknown)'
            . ' OR (p.state = :submitting AND p.submitted_at <= :stuck_before)'
            . ' OR (p.state = :created AND (p.polkurier_status_code = :cancelled OR p.status_failures >= :max_failures OR (p.simulated = :simulated AND p.status_next_check_at < :overdue_before))))';
        $parameters = [
            'unknown' => PolkurierShipmentInterface::STATE_UNKNOWN,
            'cancel_unknown' => PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN,
            'submitting' => PolkurierShipmentInterface::STATE_SUBMITTING,
            'created' => $created,
            'cancelled' => PolkurierOrderStatus::Cancelled->value,
            'max_failures' => StatusPollingPolicy::MAX_FAILURES,
            'stuck_before' => self::stored($now->modify(sprintf('-%d seconds', $this->stuckAfterSeconds))),
            'overdue_before' => self::stored($now->modify(sprintf('-%d seconds', $this->overdueGraceSeconds))),
            'simulated' => (int) $this->simulated,
        ];
        if (null !== $channelCode) {
            $sql .= ' AND c.code = :channel';
            $parameters['channel'] = $channelCode;
        }

        $counters = [];
        foreach ($this->connection->fetchAllAssociative($sql . ' GROUP BY c.code, p.environment ORDER BY c.code, p.environment', $parameters) as $row) {
            if (!is_string($row['channel_code']) || !is_string($row['environment'])) {
                continue;
            }
            $counters[] = new AttentionCounters(
                $row['channel_code'],
                $row['environment'],
                self::integer($row['unknown_count']),
                self::integer($row['cancel_unknown_count']),
                self::integer($row['stuck_count']),
                self::integer($row['cancelled_count']),
                self::integer($row['failed_count']),
                self::integer($row['overdue_count']),
            );
        }

        return $counters;
    }

    private static function stored(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATE_FORMAT);
    }

    /** SUM() yields a numeric string (or null over no matching rows), read as int. */
    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
