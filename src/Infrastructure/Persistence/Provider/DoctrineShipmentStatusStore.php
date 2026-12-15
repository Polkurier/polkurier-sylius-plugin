<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Port\ShipmentStatusStore;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncBacklogReader;
use Polkurier\SyliusPlugin\Application\Status\DueStatusCheck;
use Polkurier\SyliusPlugin\Application\Status\StatusCheckFailure;
use Polkurier\SyliusPlugin\Application\Status\StatusObservation;
use Polkurier\SyliusPlugin\Application\Status\StatusRefreshAttempt;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncBacklog;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * Status snapshot (R8, ADR-0016) and the backlog of the automatic status checks (PERF-10) over `polkurier_shipment`.
 *
 * Writes the status columns of the `created` row of one order (slot or detached) with one conditional UPDATE that
 * leaves `version` and `updated_at` alone, so a status write between loading the page and "Cancel" is no conflict.
 * The due list and the backlog share one FROM/WHERE part, so the backlog counts exactly the rows the cron would list.
 *
 * Infrastructure part of the DoctrineShipmentSubmissionStore facade, which creates it on its own connection and
 * delegates ShipmentStatusStore and StatusSyncBacklogReader to it; the service container knows only the facade. A
 * manual refresh's `status_sync` audit row is written through the shared ShipmentAttemptWriter in the same
 * SubmissionTransaction as the UPDATE.
 *
 * @internal
 */
final class DoctrineShipmentStatusStore implements ShipmentStatusStore, StatusSyncBacklogReader
{
    private const TABLE = 'polkurier_shipment';

    public function __construct(
        private readonly Connection $connection,
        private readonly SubmissionTransaction $transaction,
        private readonly ShipmentAttemptWriter $attempts,
    ) {
    }

    /**
     * Lists the `created` orders of one transport whose next check is due, oldest first, skipping unreadable rows.
     *
     * @param \DateTimeImmutable                         $now            the moment the due orders are listed at
     * @param bool                                       $simulated      true for orders of the mock transport
     * @param int                                        $limit          at most this many orders (at least 1)
     * @param string|null                                $channelCode    only orders of this channel, when given
     * @param ApiEnvironment|null                        $environment    only orders of this environment, when given
     * @param list<array{string, ApiEnvironment}>        $exceptProfiles (channel, environment) pairs to leave out
     *
     * @return list<DueStatusCheck> the due orders
     */
    public function dueForStatusSync(\DateTimeImmutable $now, bool $simulated, int $limit, ?string $channelCode = null, ?ApiEnvironment $environment = null, array $exceptProfiles = []): array
    {
        [$from, $parameters] = self::dueForStatusSyncFrom($now, $simulated);
        $sql = 'SELECT p.shipment_id, p.external_order_id, p.environment, p.status_next_check_at, c.code AS channel_code' . $from;
        if (null !== $channelCode) {
            $sql .= ' AND c.code = :channel';
            $parameters['channel'] = $channelCode;
        }
        if (null !== $environment) {
            $sql .= ' AND p.environment = :environment';
            $parameters['environment'] = $environment->value;
        }
        foreach (array_values($exceptProfiles) as $index => [$exceptChannel, $exceptEnvironment]) {
            $sql .= sprintf(' AND NOT (c.code = :except_channel_%1$d AND p.environment = :except_environment_%1$d)', $index);
            $parameters['except_channel_' . $index] = $exceptChannel;
            $parameters['except_environment_' . $index] = $exceptEnvironment->value;
        }

        $rows = $this->connection->fetchAllAssociative($sql . ' ORDER BY p.status_next_check_at, p.id LIMIT ' . max(1, $limit), $parameters);

        $due = [];
        foreach ($rows as $row) {
            $environment = is_string($row['environment']) ? ApiEnvironment::tryFrom($row['environment']) : null;
            $nextCheckAt = RowValue::date($row['status_next_check_at']);
            if (null === $environment || null === $nextCheckAt || !is_string($row['external_order_id']) || !is_string($row['channel_code'])) {
                continue;
            }
            $due[] = new DueStatusCheck(RowValue::integer($row['shipment_id']), $row['external_order_id'], $environment, $nextCheckAt, $row['channel_code']);
        }

        return $due;
    }

    /**
     * Counts the due orders of one transport without a limit, the overdue ones among them and the oldest due time.
     *
     * @param \DateTimeImmutable $now                 the moment the queue is measured at
     * @param bool               $simulated           true for orders of the mock transport
     * @param int                $overdueAfterSeconds an order due strictly more than this many seconds before $now is overdue
     *
     * @return StatusSyncBacklog the counts
     */
    public function measure(\DateTimeImmutable $now, bool $simulated, int $overdueAfterSeconds): StatusSyncBacklog
    {
        [$from, $parameters] = self::dueForStatusSyncFrom($now, $simulated);
        $parameters['overdue_before'] = RowValue::stored($now->modify(sprintf('-%d seconds', $overdueAfterSeconds)));

        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS due, SUM(CASE WHEN p.status_next_check_at < :overdue_before THEN 1 ELSE 0 END) AS overdue,'
            . ' MIN(p.status_next_check_at) AS oldest' . $from,
            $parameters,
        );
        if (false === $row) {
            return new StatusSyncBacklog(0, 0, null);
        }

        return new StatusSyncBacklog(RowValue::integerOrNull($row['due']) ?? 0, RowValue::integerOrNull($row['overdue']) ?? 0, RowValue::date($row['oldest']));
    }

    /**
     * Stores a successful status read: code, dates, next check, and the waybills, tracking URL and shipment code where
     * they are still empty; the failure counter is reset.
     *
     * @param int                       $shipmentId      Sylius shipment id
     * @param string                    $externalOrderId external order id of the order read
     * @param StatusObservation         $observation     what the API reported
     * @param \DateTimeImmutable|null   $nextCheckAt     next automatic check, or null for none
     * @param StatusRefreshAttempt|null $audit           the manual refresh to record in the same transaction, if any
     *
     * @throws SubmissionConflictException when the row is not `created` with that order
     */
    public function recordStatus(int $shipmentId, string $externalOrderId, StatusObservation $observation, ?\DateTimeImmutable $nextCheckAt, ?StatusRefreshAttempt $audit = null): void
    {
        $at = RowValue::stored($observation->observedAt);
        // status_changed_at is assigned first: MySQL evaluates SET from left to right, so it still sees the old code.
        $assignments = [
            'status_changed_at = CASE WHEN polkurier_status_code <=> :code THEN status_changed_at ELSE :at END',
            'polkurier_status_code = :code',
            'polkurier_status_date = :status_date',
            'delivered_at = :delivered_at',
            'status_checked_at = :at',
            'status_next_check_at = :next',
            'status_failures = 0',
            'status_error = NULL',
        ];
        $parameters = [
            'code' => $observation->code,
            'at' => $at,
            'status_date' => null === $observation->statusDate ? null : RowValue::stored($observation->statusDate),
            'delivered_at' => null === $observation->deliveredAt ? null : RowValue::stored($observation->deliveredAt),
            'next' => null === $nextCheckAt ? null : RowValue::stored($nextCheckAt),
        ];
        // R8 S4: waybills, tracking URL and shipment code fill only the fields that are still empty, each on its own.
        if ([] !== $observation->waybills) {
            $assignments[] = 'waybills = CASE WHEN waybills IS NULL OR JSON_LENGTH(waybills) = 0 THEN :waybills ELSE waybills END';
            $parameters['waybills'] = json_encode($observation->waybills, \JSON_THROW_ON_ERROR);
        }
        if (null !== $observation->trackingUrl) {
            $assignments[] = "tracking_url = CASE WHEN tracking_url IS NULL OR tracking_url = '' THEN :tracking_url ELSE tracking_url END";
            $parameters['tracking_url'] = $observation->trackingUrl;
        }
        if (null !== $observation->shipmentCode) {
            $assignments[] = "shipment_code = CASE WHEN shipment_code IS NULL OR shipment_code = '' THEN :shipment_code ELSE shipment_code END";
            $parameters['shipment_code'] = $observation->shipmentCode;
        }

        $this->updateStatus($shipmentId, $externalOrderId, $assignments, $parameters, $audit);
    }

    /**
     * Stores a failed status read: the failure counter grows (capped), the error and the next check are set.
     *
     * @param int                       $shipmentId      Sylius shipment id
     * @param string                    $externalOrderId external order id of the order read
     * @param StatusCheckFailure        $failure         why the read failed
     * @param \DateTimeImmutable|null   $nextCheckAt     next automatic check, or null for none
     * @param StatusRefreshAttempt|null $audit           the manual refresh to record in the same transaction, if any
     *
     * @throws SubmissionConflictException when the row is not `created` with that order
     */
    public function recordStatusFailure(int $shipmentId, string $externalOrderId, StatusCheckFailure $failure, ?\DateTimeImmutable $nextCheckAt, ?StatusRefreshAttempt $audit = null): void
    {
        $this->updateStatus($shipmentId, $externalOrderId, [
            'status_failures = LEAST(status_failures + 1, 32767)',
            'status_error = :error',
            'status_next_check_at = :next',
        ], [
            'error' => $failure->value,
            'next' => null === $nextCheckAt ? null : RowValue::stored($nextCheckAt),
        ], $audit);
    }

    /**
     * The FROM, JOIN and WHERE part shared by dueForStatusSync() and measure(), so the backlog counts exactly the rows
     * the cron would list. The channel comes from the Sylius order of the shipment; a row whose order or channel is
     * gone is skipped by both.
     *
     * @return array{string, array<string, int|string>} the SQL fragment (starting with " FROM") and its parameters
     */
    private static function dueForStatusSyncFrom(\DateTimeImmutable $now, bool $simulated): array
    {
        return [
            ' FROM ' . self::TABLE . ' p'
            . ' INNER JOIN sylius_shipment s ON s.id = p.shipment_id'
            . ' INNER JOIN sylius_order o ON o.id = s.order_id'
            . ' INNER JOIN sylius_channel c ON c.id = o.channel_id'
            . ' WHERE p.status_next_check_at <= :now AND p.state = :created AND p.simulated = :simulated',
            [
                'now' => RowValue::stored($now),
                'created' => PolkurierShipmentInterface::STATE_CREATED,
                'simulated' => (int) $simulated,
            ],
        ];
    }

    /**
     * One conditional UPDATE of the status columns of the `created` row of that order (slot or detached); `version` and
     * `updated_at` stay. Without an audit that is the whole write. A manual refresh passes its audit: the row is then
     * locked first and the UPDATE and the `status_sync` attempt row share one transaction, so the 60 s rule sees
     * exactly the refreshes whose snapshot was stored.
     *
     * @param list<string>                $assignments
     * @param array<string, string|null> $parameters
     *
     * @throws SubmissionConflictException when the row is not `created` with that order
     */
    private function updateStatus(int $shipmentId, string $externalOrderId, array $assignments, array $parameters, ?StatusRefreshAttempt $audit): void
    {
        if (null === $audit) {
            $this->updateStatusRow($shipmentId, $externalOrderId, $assignments, $parameters);

            return;
        }

        $this->transaction->guarded(function () use ($shipmentId, $externalOrderId, $assignments, $parameters, $audit): void {
            $row = $this->connection->fetchAssociative(
                'SELECT id, external_application_id FROM ' . self::TABLE
                . ' WHERE shipment_id = :shipment AND state = :created AND external_order_id = :external FOR UPDATE',
                ['shipment' => $shipmentId, 'created' => PolkurierShipmentInterface::STATE_CREATED, 'external' => $externalOrderId],
            );
            if (false === $row) {
                throw new SubmissionConflictException('The shipment has no created order with this external_order_id.');
            }

            $this->updateStatusRow($shipmentId, $externalOrderId, $assignments, $parameters);
            $this->attempts->insert(
                shipmentId: $shipmentId,
                polkurierShipmentId: RowValue::integer($row['id']),
                operation: AttemptOperation::StatusSync,
                environment: $audit->environment->value,
                host: mb_substr($audit->host, 0, 255),
                externalApplicationId: RowValue::text($row['external_application_id']),
                externalOrderId: $externalOrderId,
                correlationId: $audit->correlationId,
                result: $audit->result,
                simulated: (int) $audit->simulated,
                adminUserId: $audit->adminUserId,
                startedAt: $audit->startedAt->format(RowValue::DATE_FORMAT),
                finishedAt: $audit->finishedAt->format(RowValue::DATE_FORMAT),
                accountKey: $audit->accountKey,
                failure: $audit->failure,
            );
        });
    }

    /**
     * The conditional UPDATE itself. MySQL reports changed rows, not matched ones, so a write that changes nothing is
     * told apart from a missing row by a second read.
     *
     * @param list<string>                $assignments
     * @param array<string, string|null> $parameters
     *
     * @throws SubmissionConflictException when the row is not `created` with that order
     */
    private function updateStatusRow(int $shipmentId, string $externalOrderId, array $assignments, array $parameters): void
    {
        $guard = ' WHERE shipment_id = :shipment AND state = :created AND external_order_id = :external';
        $keys = ['shipment' => $shipmentId, 'created' => PolkurierShipmentInterface::STATE_CREATED, 'external' => $externalOrderId];

        $updated = $this->connection->executeStatement('UPDATE ' . self::TABLE . ' SET ' . implode(', ', $assignments) . $guard, $parameters + $keys);
        if (0 === $updated && false === $this->connection->fetchOne('SELECT 1 FROM ' . self::TABLE . $guard, $keys)) {
            throw new SubmissionConflictException('The shipment has no created order with this external_order_id.');
        }
    }
}
