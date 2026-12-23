<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Polkurier\SyliusPlugin\Application\Port\Result\StatusEmailBacklog;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailStore;
use Polkurier\SyliusPlugin\Application\StatusEmail\DueStatusEmail;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailPolicy;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailRecord;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailState;
use Polkurier\SyliusPlugin\Application\Tracking\CustomerOrderTracking;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * StatusEmailStore and StatusEmailBacklogReader over `polkurier_shipment`, `sylius_shipment`, `sylius_order`, `sylius_channel`,
 * `polkurier_channel_shipping_defaults` and the log `polkurier_status_email` (ADR-0027).
 *
 * Infrastructure adapter on the DBAL connection, like the other plugin stores. due() and countDue() are one SELECT each:
 * the order's own channel is joined to that channel's shipping defaults, so a channel without settings or without a status
 * list yields nothing and another channel's list can never apply (invariant 6). Only whitelisted columns are read, never a
 * recipient or customer column (invariant 7). claim() is a conditional INSERT ... SELECT that re-checks the Polkurier order
 * in the same statement (invariant 10); the unique index (external_order_id, status_code) is what stops two runs from both
 * reserving a pair (invariant 2). All values are bound parameters; dates are stored in the application's time zone, as
 * every other date the plugin writes. Exception messages carry no data.
 *
 * @internal
 */
final class DoctrineStatusEmailStore implements StatusEmailStore, StatusEmailBacklogReader
{
    private const LOG = 'polkurier_status_email';

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /** The shared FROM and WHERE of due() and countDue(); parameters: codes, ending, fresh, born, max, optional channel. */
    private const DUE_FROM = ' FROM polkurier_shipment p'
        . ' INNER JOIN sylius_shipment s ON s.id = p.shipment_id'
        . ' INNER JOIN sylius_order o ON o.id = s.order_id'
        . ' INNER JOIN sylius_channel c ON c.id = o.channel_id'
        . ' INNER JOIN polkurier_channel_shipping_defaults d ON d.channel_id = o.channel_id AND d.customer_status_emails_since IS NOT NULL'
        . ' LEFT JOIN polkurier_status_email l ON l.external_order_id = p.external_order_id AND l.status_code = p.polkurier_status_code'
        . ' WHERE p.state = :created AND p.simulated = 0 AND p.external_order_id IS NOT NULL'
        . ' AND p.polkurier_status_code IN (:codes)'
        . ' AND JSON_CONTAINS(d.customer_status_emails, JSON_QUOTE(p.polkurier_status_code))'
        . ' AND p.status_changed_at >= GREATEST(d.customer_status_emails_since, CAST(:fresh AS DATETIME))'
        . ' AND COALESCE(p.resolved_at, p.submitted_at) >= :born'
        . ' AND (l.id IS NULL OR (l.state = :failed AND l.attempts < :max))'
        . ' AND NOT EXISTS (SELECT 1 FROM polkurier_status_email b WHERE b.external_order_id = p.external_order_id'
        . ' AND b.status_code IN (:ending) AND b.state IN (:blocking))';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function due(\DateTimeImmutable $now, int $limit, ?string $channelCode = null): array
    {
        if ($limit < 1) {
            return [];
        }

        $sql = 'SELECT p.shipment_id, p.external_order_id, p.polkurier_status_code, p.waybills, p.tracking_url, p.status_checked_at,'
            . ' p.delivered_at, o.id AS order_id, c.code AS channel_code, l.attempts AS log_attempts'
            . self::DUE_FROM
            . (null === $channelCode ? '' : ' AND c.code = :channel')
            . ' ORDER BY p.status_changed_at, p.id LIMIT ' . $limit;
        [$parameters, $types] = $this->dueParameters($now, $channelCode);

        $due = [];
        foreach ($this->connection->fetchAllAssociative($sql, $parameters, $types) as $row) {
            $status = PolkurierOrderStatus::fromCode(is_string($row['polkurier_status_code']) ? $row['polkurier_status_code'] : null);
            if (!is_string($row['external_order_id']) || !is_string($row['channel_code']) || !is_numeric($row['order_id']) || !is_numeric($row['shipment_id'])) {
                continue;
            }
            $due[] = new DueStatusEmail(
                (int) $row['order_id'],
                (int) $row['shipment_id'],
                $row['external_order_id'],
                $row['channel_code'],
                $status,
                new CustomerOrderTracking(
                    $status,
                    true,
                    self::decodeList($row['waybills']),
                    is_string($row['tracking_url']) ? $row['tracking_url'] : null,
                    self::date($row['status_checked_at']),
                    self::date($row['delivered_at']),
                ),
                is_numeric($row['log_attempts']) ? (int) $row['log_attempts'] : 0,
            );
        }

        return $due;
    }

    public function countDue(\DateTimeImmutable $now, ?string $channelCode = null): int
    {
        [$parameters, $types] = $this->dueParameters($now, $channelCode);
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*)' . self::DUE_FROM . (null === $channelCode ? '' : ' AND c.code = :channel'),
            $parameters,
            $types,
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    public function measure(\DateTimeImmutable $now, int $overdueAfterSeconds, int $recentSeconds): StatusEmailBacklog
    {
        $overdueBefore = self::stored($now->modify(sprintf('-%d seconds', $overdueAfterSeconds)));
        [$parameters, $types] = $this->dueParameters($now, null);
        // The plain bound on status_changed_at follows from the GREATEST() of DUE_FROM, but only it can use the index.
        $queue = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS due, SUM(p.status_changed_at < CAST(:overdue_before AS DATETIME)) AS overdue, MIN(p.status_changed_at) AS oldest_change_at'
            . self::DUE_FROM . ' AND p.status_changed_at >= CAST(:fresh AS DATETIME)',
            $parameters + ['overdue_before' => $overdueBefore],
            $types,
        );
        // An entry keeps its created_at when a failed send is retried, which can go on for FRESHNESS_SECONDS.
        $log = $this->connection->fetchAssociative(
            'SELECT SUM(l.state = :failed AND l.attempts >= :max AND l.finished_at >= CAST(:recent AS DATETIME)) AS given_up,'
            . ' SUM(l.state = :sending AND l.created_at < CAST(:overdue_before AS DATETIME)) AS unsettled'
            . ' FROM ' . self::LOG . ' l WHERE l.created_at >= CAST(:logged_after AS DATETIME)',
            [
                'failed' => StatusEmailState::Failed->value,
                'max' => StatusEmailPolicy::MAX_ATTEMPTS,
                'recent' => self::stored($now->modify(sprintf('-%d seconds', $recentSeconds))),
                'sending' => StatusEmailState::Sending->value,
                'overdue_before' => $overdueBefore,
                'logged_after' => self::stored($now->modify(sprintf('-%d seconds', $recentSeconds + StatusEmailPolicy::FRESHNESS_SECONDS))),
            ],
            ['max' => ParameterType::INTEGER],
        );
        if (false === $queue || false === $log) {
            throw new \UnexpectedValueException('A status e-mail backlog query returned no row.');
        }

        // SUM over no rows is NULL.
        return new StatusEmailBacklog(
            RowValue::integer($queue['due']),
            RowValue::integerOrNull($queue['overdue']) ?? 0,
            self::date($queue['oldest_change_at']),
            RowValue::integerOrNull($log['given_up']) ?? 0,
            RowValue::integerOrNull($log['unsettled']) ?? 0,
        );
    }

    public function claim(DueStatusEmail $due, string $correlationId, \DateTimeImmutable $now): bool
    {
        $code = $due->status->value;
        $order = [
            'external' => $due->externalOrderId,
            'code' => $code,
            'created' => PolkurierShipmentInterface::STATE_CREATED,
        ];

        try {
            $inserted = (int) $this->connection->executeStatement(
                'INSERT INTO ' . self::LOG . ' (external_order_id, status_code, state, attempts, correlation_id, created_at)'
                . ' SELECT p.external_order_id, p.polkurier_status_code, :sending, 1, :correlation, :now FROM polkurier_shipment p'
                . ' WHERE p.external_order_id = :external AND p.state = :created AND p.simulated = 0 AND p.polkurier_status_code = :code',
                $order + ['sending' => StatusEmailState::Sending->value, 'correlation' => $correlationId, 'now' => self::stored($now)],
            );
            if (1 === $inserted) {
                return true;
            }
        } catch (UniqueConstraintViolationException) {
            // The pair is logged already: only a failed entry with attempts left may be taken again, below.
        }

        $updated = (int) $this->connection->executeStatement(
            'UPDATE ' . self::LOG . ' e SET e.state = :sending, e.attempts = e.attempts + 1, e.correlation_id = :correlation, e.finished_at = NULL'
            . ' WHERE e.external_order_id = :external AND e.status_code = :code AND e.state = :failed AND e.attempts < :max'
            . ' AND EXISTS (SELECT 1 FROM polkurier_shipment p WHERE p.external_order_id = :external AND p.state = :created'
            . ' AND p.simulated = 0 AND p.polkurier_status_code = :code)',
            $order + [
                'sending' => StatusEmailState::Sending->value,
                'correlation' => $correlationId,
                'failed' => StatusEmailState::Failed->value,
                'max' => StatusEmailPolicy::MAX_ATTEMPTS,
            ],
            ['max' => ParameterType::INTEGER],
        );

        return 1 === $updated;
    }

    public function settle(DueStatusEmail $due, StatusEmailState $state, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . self::LOG . ' SET state = :state, finished_at = :now WHERE external_order_id = :external AND status_code = :code',
            ['state' => $state->value, 'now' => self::stored($now), 'external' => $due->externalOrderId, 'code' => $due->status->value],
        );
    }

    public function prune(\DateTimeImmutable $before): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM ' . self::LOG . ' WHERE created_at < :before',
            ['before' => self::stored($before)],
        );
    }

    public function recordsOf(array $externalOrderIds): array
    {
        if ([] === $externalOrderIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT external_order_id, status_code, state, attempts, created_at, finished_at FROM ' . self::LOG
            . ' WHERE external_order_id IN (:ids) ORDER BY created_at, id',
            ['ids' => array_values($externalOrderIds)],
            ['ids' => ArrayParameterType::STRING],
        );

        $records = [];
        foreach ($rows as $row) {
            $state = is_string($row['state']) ? StatusEmailState::tryFrom($row['state']) : null;
            $createdAt = self::date($row['created_at']);
            if (null === $state || null === $createdAt || !is_string($row['external_order_id'])) {
                continue;
            }
            $records[$row['external_order_id']][] = new StatusEmailRecord(
                $row['external_order_id'],
                PolkurierOrderStatus::fromCode(is_string($row['status_code']) ? $row['status_code'] : null),
                $state,
                is_numeric($row['attempts']) ? (int) $row['attempts'] : 0,
                $createdAt,
                self::date($row['finished_at']),
            );
        }

        return $records;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, ArrayParameterType|ParameterType>} bound values and their types for DUE_FROM
     */
    private function dueParameters(\DateTimeImmutable $now, ?string $channelCode): array
    {
        $parameters = [
            'created' => PolkurierShipmentInterface::STATE_CREATED,
            'codes' => array_map(static fn (PolkurierOrderStatus $status): string => $status->value, PolkurierOrderStatus::customerEmailStatuses()),
            'fresh' => self::stored($now->modify(sprintf('-%d seconds', StatusEmailPolicy::FRESHNESS_SECONDS))),
            'born' => self::stored(StatusEmailPolicy::orderBornAfter($now)),
            'failed' => StatusEmailState::Failed->value,
            'max' => StatusEmailPolicy::MAX_ATTEMPTS,
            'ending' => array_map(
                static fn (PolkurierOrderStatus $status): string => $status->value,
                array_values(array_filter(PolkurierOrderStatus::customerEmailStatuses(), static fn (PolkurierOrderStatus $status): bool => $status->endsCustomerEmails())),
            ),
            'blocking' => [StatusEmailState::Sent->value, StatusEmailState::Sending->value],
        ];
        $types = [
            'codes' => ArrayParameterType::STRING,
            'ending' => ArrayParameterType::STRING,
            'blocking' => ArrayParameterType::STRING,
            'max' => ParameterType::INTEGER,
        ];
        if (null !== $channelCode) {
            $parameters['channel'] = $channelCode;
        }

        return [$parameters, $types];
    }

    private static function stored(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATE_FORMAT);
    }

    /**
     * @return array<mixed> the entries of a stored JSON list; empty for invalid JSON or anything but a list
     */
    private static function decodeList(mixed $stored): array
    {
        if (!is_string($stored)) {
            return [];
        }

        try {
            $list = json_decode($stored, true, 3, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($list) && array_is_list($list) ? $list : [];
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
