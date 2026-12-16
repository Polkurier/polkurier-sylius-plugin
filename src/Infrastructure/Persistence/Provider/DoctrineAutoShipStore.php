<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Polkurier\SyliusPlugin\Application\AutoShip\AutoShipPolicy;
use Polkurier\SyliusPlugin\Application\Port\AutoShipStore;
use Polkurier\SyliusPlugin\Application\Port\Result\DueAutoShip;
use Polkurier\SyliusPlugin\Domain\Shipment\AutoShipRule;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * AutoShipStore over `polkurier_shipment`, `sylius_shipment`, `sylius_order`, `sylius_channel` and
 * `polkurier_channel_shipping_defaults` (ADR-0034).
 *
 * Infrastructure adapter on the DBAL connection, like the other plugin stores; it only reads. Each method is one SELECT:
 * the order's own channel is joined to that channel's shipping defaults with a rule and a "since" date, so a channel
 * without a rule yields nothing and another channel's rule can never apply (invariants 2 and 4). The rule clauses are
 * built from AutoShipRule, one per case, with the event column of ADR-0034 M8: `resolved_at` for Created (and at least
 * one waybill), `status_changed_at` for the status rules. A Sylius shipment with several qualifying Polkurier orders
 * (slot and detached ones, ADR-0024) appears once, from its earliest event (M5): ROW_NUMBER over the shipment.
 * Only identifier and setting columns are read, never a recipient or customer column. All values are bound parameters;
 * dates are compared in the application's time zone, as the plugin stores them.
 *
 * @internal
 */
final class DoctrineAutoShipStore implements AutoShipStore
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

        [$where, $parameters, $types] = $this->where($now, $channelCode, null);
        $sql = 'SELECT q.shipment_id, q.order_id, q.external_order_id, q.channel_code, q.auto_ship_email, q.event_at FROM ('
            . 'SELECT ' . self::COLUMNS . ', ROW_NUMBER() OVER (PARTITION BY p.shipment_id ORDER BY ' . self::EVENT . ', p.id) AS position'
            . $where
            . ') q WHERE q.position = 1 ORDER BY q.event_at, q.shipment_id LIMIT ' . $limit;

        return $this->hydrate($this->connection->fetchAllAssociative($sql, $parameters, $types));
    }

    public function countDue(\DateTimeImmutable $now, ?string $channelCode = null): int
    {
        [$where, $parameters, $types] = $this->where($now, $channelCode, null);
        $count = $this->connection->fetchOne('SELECT COUNT(DISTINCT p.shipment_id)' . $where, $parameters, $types);

        return is_numeric($count) ? (int) $count : 0;
    }

    public function dueFor(int $shipmentId, \DateTimeImmutable $now): ?DueAutoShip
    {
        [$where, $parameters, $types] = $this->where($now, null, $shipmentId);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . $where . ' ORDER BY event_at, p.id LIMIT 1',
            $parameters,
            $types,
        );

        return $this->hydrate($rows)[0] ?? null;
    }

    /** The event that starts the rule's window: resolution for Created, the last status change otherwise (M8). */
    private const EVENT = 'CASE WHEN d.auto_ship_rule = :rule_created THEN p.resolved_at ELSE p.status_changed_at END';

    /** Whitelisted columns of the row: identifiers and the channel's e-mail switch, never customer data. */
    private const COLUMNS = 'p.shipment_id, o.id AS order_id, p.external_order_id, c.code AS channel_code, d.auto_ship_email, '
        . self::EVENT . ' AS event_at';

    /**
     * The shared FROM and WHERE of every query, with its bound values.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ArrayParameterType|ParameterType>}
     */
    private function where(\DateTimeImmutable $now, ?string $channelCode, ?int $shipmentId): array
    {
        $parameters = [
            'created' => PolkurierShipmentInterface::STATE_CREATED,
            'ready' => self::READY,
            'fresh' => self::stored($now->modify(sprintf('-%d days', AutoShipPolicy::MAX_EVENT_AGE_DAYS))),
            'rule_created' => AutoShipRule::Created->value,
        ];
        $types = [];

        $clauses = [];
        foreach (AutoShipRule::cases() as $rule) {
            $key = 'rule_' . $rule->value;
            $parameters[$key] = $rule->value;
            if (AutoShipRule::Created === $rule) {
                $clauses[] = '(d.auto_ship_rule = :' . $key . ' AND JSON_LENGTH(p.waybills) > 0'
                    . ' AND p.resolved_at >= GREATEST(d.auto_ship_since, CAST(:fresh AS DATETIME)))';

                continue;
            }
            $parameters['codes_' . $rule->value] = array_map(static fn (PolkurierOrderStatus $status): string => $status->value, $rule->triggerStatuses());
            $types['codes_' . $rule->value] = ArrayParameterType::STRING;
            $clauses[] = '(d.auto_ship_rule = :' . $key . ' AND p.polkurier_status_code IN (:codes_' . $rule->value . ')'
                . ' AND p.status_changed_at >= GREATEST(d.auto_ship_since, CAST(:fresh AS DATETIME)))';
        }

        $sql = ' FROM polkurier_shipment p'
            . ' INNER JOIN sylius_shipment s ON s.id = p.shipment_id'
            . ' INNER JOIN sylius_order o ON o.id = s.order_id'
            . ' INNER JOIN sylius_channel c ON c.id = o.channel_id'
            . ' INNER JOIN polkurier_channel_shipping_defaults d ON d.channel_id = o.channel_id'
            . ' AND d.auto_ship_rule IS NOT NULL AND d.auto_ship_since IS NOT NULL'
            . ' WHERE p.state = :created AND p.simulated = 0 AND p.external_order_id IS NOT NULL AND s.state = :ready'
            . ' AND (' . implode(' OR ', $clauses) . ')';

        if (null !== $channelCode) {
            $sql .= ' AND c.code = :channel';
            $parameters['channel'] = $channelCode;
        }
        if (null !== $shipmentId) {
            $sql .= ' AND p.shipment_id = :shipment';
            $parameters['shipment'] = $shipmentId;
            $types['shipment'] = ParameterType::INTEGER;
        }

        return [$sql, $parameters, $types];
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
