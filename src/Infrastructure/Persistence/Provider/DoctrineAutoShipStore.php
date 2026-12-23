<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Polkurier\SyliusPlugin\Application\AutoShip\AutoShipPolicy;
use Polkurier\SyliusPlugin\Application\Port\AutoShipBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\AutoShipStore;
use Polkurier\SyliusPlugin\Application\Port\Result\AutoShipBacklog;
use Polkurier\SyliusPlugin\Application\Port\Result\DueAutoShip;
use Polkurier\SyliusPlugin\Domain\Shipment\AutoShipRule;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * AutoShipStore and AutoShipBacklogReader over `polkurier_shipment`, `sylius_shipment`, `sylius_order`, `sylius_channel` and
 * `polkurier_channel_shipping_defaults` (ADR-0034).
 *
 * Infrastructure adapter on the DBAL connection, like the other plugin stores, so it keeps working after a failed ship
 * closed the entity manager. Each method is one statement. The only write, markAttempted(), sets
 * `auto_ship_attempted_at` and leaves `version` and `updated_at` alone, so it is never a conflict for an admin action.
 * In the queries the order's own channel is joined to that channel's shipping defaults, so a channel without a rule or
 * its "since" date yields nothing and another channel's rule can never apply (invariants 2 and 4). The rule conditions are
 * built from AutoShipRule, one per case, with the event column of ADR-0034 M8: `resolved_at` for Created (and at least
 * one waybill), `status_changed_at` for the status rules. A Sylius shipment with several qualifying Polkurier orders
 * (slot and detached ones, ADR-0024) appears once, from its earliest event (M5): ROW_NUMBER over the shipment. due()
 * orders by the latest attempt among those orders (MAX over the shipment ignores the NULL of an order added later):
 * never attempted first, then least recently attempted, then oldest event.
 * Only identifier and setting columns are read, never a recipient or customer column. All values are bound parameters;
 * dates are compared in the application's time zone, as the plugin stores them.
 *
 * @internal
 */
final class DoctrineAutoShipStore implements AutoShipStore, AutoShipBacklogReader
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /** Sylius shipment state from which `ship` is allowed; the cheap pre-filter, Sylius `can()` still decides. */
    private const READY = 'ready';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function due(\DateTimeImmutable $now, int $limit, ?string $channelCode = null): array
    {
        if ($limit < 1) {
            return [];
        }

        [$candidates, $parameters, $types] = $this->candidates($now, $channelCode, null);
        $sql = 'SELECT q.shipment_id, q.order_id, q.external_order_id, q.channel_code, q.auto_ship_email, q.event_at FROM ('
            . 'SELECT u.*, ROW_NUMBER() OVER (PARTITION BY u.shipment_id ORDER BY u.event_at, u.row_id) AS position,'
            . ' MAX(u.auto_ship_attempted_at) OVER (PARTITION BY u.shipment_id) AS attempted_at'
            . ' FROM (' . $candidates . ') u'
            . ') q WHERE q.position = 1 ORDER BY q.attempted_at IS NOT NULL, q.attempted_at, q.event_at, q.shipment_id LIMIT ' . $limit;

        return $this->hydrate($this->connection->fetchAllAssociative($sql, $parameters, $types));
    }

    public function countDue(\DateTimeImmutable $now, ?string $channelCode = null): int
    {
        [$candidates, $parameters, $types] = $this->candidates($now, $channelCode, null);
        $count = $this->connection->fetchOne('SELECT COUNT(DISTINCT u.shipment_id) FROM (' . $candidates . ') u', $parameters, $types);

        return is_numeric($count) ? (int) $count : 0;
    }

    public function measure(\DateTimeImmutable $now, int $overdueAfterSeconds): AutoShipBacklog
    {
        [$candidates, $parameters, $types] = $this->candidates($now, null, null);
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS due, SUM(q.event_at < CAST(:overdue_before AS DATETIME)) AS overdue,'
            . ' SUM(q.attempted_at IS NOT NULL) AS attempted, MIN(q.event_at) AS oldest_event_at FROM ('
            . 'SELECT u.shipment_id, MIN(u.event_at) AS event_at, MAX(u.auto_ship_attempted_at) AS attempted_at'
            . ' FROM (' . $candidates . ') u GROUP BY u.shipment_id) q',
            $parameters + ['overdue_before' => self::stored($now->modify(sprintf('-%d seconds', $overdueAfterSeconds)))],
            $types,
        );
        if (false === $row) {
            throw new \UnexpectedValueException('The automatic ship backlog query returned no row.');
        }

        // SUM over no rows is NULL.
        return new AutoShipBacklog(
            RowValue::integer($row['due']),
            RowValue::integerOrNull($row['overdue']) ?? 0,
            RowValue::integerOrNull($row['attempted']) ?? 0,
            self::date($row['oldest_event_at']),
        );
    }

    public function dueFor(int $shipmentId, \DateTimeImmutable $now): ?DueAutoShip
    {
        [$candidates, $parameters, $types] = $this->candidates($now, null, $shipmentId);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.* FROM (' . $candidates . ') u ORDER BY u.event_at, u.row_id LIMIT 1',
            $parameters,
            $types,
        );

        return $this->hydrate($rows)[0] ?? null;
    }

    public function markAttempted(int $shipmentId, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE polkurier_shipment SET auto_ship_attempted_at = :at WHERE shipment_id = :shipment AND state = :created',
            ['at' => self::stored($at), 'shipment' => $shipmentId, 'created' => PolkurierShipmentInterface::STATE_CREATED],
            ['shipment' => ParameterType::INTEGER],
        );
    }

    /**
     * Every qualifying Polkurier order, one SELECT per event column joined with UNION ALL, with the bound values.
     *
     * The event that starts the rule's window is the resolution for Created and the last status change otherwise (M8). One
     * query with both columns in an OR reads the whole history of created orders; a branch per column lets the database
     * start from the index on that column and read the last days only (measured, ADR-0034 annex 2026-12-22). A channel
     * has one rule, so no order appears in both branches.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ArrayParameterType|ParameterType>}
     */
    private function candidates(\DateTimeImmutable $now, ?string $channelCode, ?int $shipmentId): array
    {
        $parameters = [
            'created' => PolkurierShipmentInterface::STATE_CREATED,
            'ready' => self::READY,
            'fresh' => self::stored($now->modify(sprintf('-%d days', AutoShipPolicy::MAX_EVENT_AGE_DAYS))),
        ];
        $types = [];
        $filter = '';
        if (null !== $channelCode) {
            $filter .= ' AND c.code = :channel';
            $parameters['channel'] = $channelCode;
        }
        if (null !== $shipmentId) {
            $filter .= ' AND p.shipment_id = :shipment';
            $parameters['shipment'] = $shipmentId;
            $types['shipment'] = ParameterType::INTEGER;
        }

        $statusRules = [];
        foreach (AutoShipRule::cases() as $rule) {
            $parameters['rule_' . $rule->value] = $rule->value;
            if (AutoShipRule::Created === $rule) {
                continue;
            }
            $parameters['codes_' . $rule->value] = array_map(static fn (PolkurierOrderStatus $status): string => $status->value, $rule->triggerStatuses());
            $types['codes_' . $rule->value] = ArrayParameterType::STRING;
            $statusRules[] = sprintf('(d.auto_ship_rule = :rule_%1$s AND p.polkurier_status_code IN (:codes_%1$s))', $rule->value);
        }

        $sql = self::branch('p.resolved_at', 'd.auto_ship_rule = :rule_' . AutoShipRule::Created->value . ' AND JSON_LENGTH(p.waybills) > 0') . $filter
            . ' UNION ALL ' . self::branch('p.status_changed_at', '(' . implode(' OR ', $statusRules) . ')') . $filter;

        return [$sql, $parameters, $types];
    }

    /**
     * The orders whose event column lies in the window and which meet the rule condition. Selects identifiers, the
     * channel's e-mail switch and the attempt time only, never customer data.
     *
     * @param string $event     `resolved_at` or `status_changed_at` of the order; a literal of this class
     * @param string $condition SQL condition of the rules that use this event
     */
    private static function branch(string $event, string $condition): string
    {
        return 'SELECT p.shipment_id, o.id AS order_id, p.external_order_id, c.code AS channel_code, d.auto_ship_email,'
            . ' ' . $event . ' AS event_at, p.id AS row_id, p.auto_ship_attempted_at'
            . ' FROM polkurier_shipment p'
            . ' INNER JOIN sylius_shipment s ON s.id = p.shipment_id'
            . ' INNER JOIN sylius_order o ON o.id = s.order_id'
            . ' INNER JOIN sylius_channel c ON c.id = o.channel_id'
            . ' INNER JOIN polkurier_channel_shipping_defaults d ON d.channel_id = o.channel_id'
            . ' WHERE p.state = :created AND p.simulated = 0 AND p.external_order_id IS NOT NULL AND s.state = :ready'
            . ' AND ' . $event . ' >= CAST(:fresh AS DATETIME) AND ' . $event . ' >= d.auto_ship_since AND ' . $condition;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<DueAutoShip>
     */
    private function hydrate(array $rows): array
    {
        $due = [];
        foreach ($rows as $row) {
            $eventAt = self::date($row['event_at'] ?? null);
            if (!is_numeric($row['shipment_id']) || !is_numeric($row['order_id']) || !is_string($row['external_order_id']) ||
                !is_string($row['channel_code']) || null === $eventAt) {
                continue;
            }

            $due[] = new DueAutoShip(
                (int) $row['shipment_id'],
                (int) $row['order_id'],
                $row['external_order_id'],
                $row['channel_code'],
                (bool) $row['auto_ship_email'],
                $eventAt,
            );
        }

        return $due;
    }

    private static function stored(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATE_FORMAT);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || '' === $value) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
