<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Port\RetentionStore;
use Polkurier\SyliusPlugin\Application\Retention\RetentionBatch;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * RetentionStore over `polkurier_shipment` and `polkurier_shipment_attempt` (R10 S6, ADR-0019 D7).
 *
 * Infrastructure adapter on the DBAL connection, like the other plugin stores. Each batch selects at most $limit ids
 * above the previous batch (keyset on the primary key), then writes them in one short transaction with the whole
 * eligibility condition repeated in the UPDATE / DELETE, so a row whose state changed in between is left alone. The
 * anonymisation does not touch `version` or `updated_at`, as the status writes do not: it changes no business state.
 * Rows qualify when they are final (inactive history, delivered / returned / cancelled in Polkurier) or when nobody
 * works on them any more: a created order not checked for the whole period, also one whose status cron is stopped,
 * and a draft untouched for the period (it loses only its address override and fingerprint).
 * The batches walk the primary key (range scan, `state` and `started_at` indexes as alternatives, the open-order check
 * through the unique `external_order_id`), so one run reads each table at most once, with no new index. Dates are compared
 * in the application's time zone, as the plugin writes them. Exception messages carry no data.
 *
 * @internal
 */
final class DoctrineRetentionStore implements RetentionStore
{
    private const SHIPMENTS = 'polkurier_shipment';

    private const ATTEMPTS = 'polkurier_shipment_attempt';

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /**
     * A shipment row nobody works on or checks any more (see RetentionStore) with personal data still set; parameters
     * :cutoff and the lists below. "Unscheduled" is a created row whose next automatic check is not set or is overdue by
     * more than the period (a stopped status cron). A created row in a final status (:final_codes) counts from the status
     * change; any other created row (also without a status) from its last check, else its resolution, else its submission.
     * A draft counts from its last change. A row cancelled in Polkurier (:remote_cancelled) is still active until an
     * admin acknowledges it and may return to draft for re-shipping, so only its frozen request counts as personal data
     * here: the override stays. The refusal text (ADR-0029) is recipient-class data like the frozen request and counts as well.
     */
    private const EXPIRED_SHIPMENT = '((state = :cancelled AND active_marker IS NULL AND cancelled_at < :cutoff)'
        . ' OR (state = :created AND polkurier_status_code IN (:final_codes)'
        . ' AND (status_next_check_at IS NULL OR status_next_check_at < :cutoff) AND status_changed_at < :cutoff)'
        . ' OR (state = :created AND (polkurier_status_code IS NULL OR polkurier_status_code NOT IN (:final_codes))'
        . ' AND (status_next_check_at IS NULL OR status_next_check_at < :cutoff)'
        . ' AND COALESCE(status_checked_at, resolved_at, submitted_at) < :cutoff)'
        . ' OR (state = :draft AND COALESCE(updated_at, created_at) < :cutoff))'
        . ' AND (request_snapshot IS NOT NULL OR refusal_text IS NOT NULL OR ((state <> :created OR polkurier_status_code IS NULL OR polkurier_status_code <> :remote_cancelled)'
        . ' AND (recipient_override IS NOT NULL OR recipient_fingerprint IS NOT NULL)))';

    /** The write clears the frozen request always, and the override with its fingerprint unless the row is a remotely cancelled one. */
    private const ANONYMISE_SHIPMENT = 'request_snapshot = NULL, refusal_text = NULL,'
        . ' recipient_override = IF(state = :created AND polkurier_status_code = :remote_cancelled, recipient_override, NULL),'
        . ' recipient_fingerprint = IF(state = :created AND polkurier_status_code = :remote_cancelled, recipient_fingerprint, NULL)';

    /** A read attempt before the cutoff whose order is not in an open state; table alias `a`. */
    private const EXPIRED_ATTEMPT = 'a.operation IN (:read_operations) AND a.started_at < :cutoff'
        . ' AND NOT EXISTS (SELECT 1 FROM ' . self::SHIPMENTS . ' s WHERE s.external_order_id = a.external_order_id AND s.state IN (:open_states))';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function countExpiredShipments(\DateTimeImmutable $cutoff): int
    {
        [$parameters, $types] = self::shipmentParameters($cutoff);

        return self::integer($this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::SHIPMENTS . ' WHERE ' . self::EXPIRED_SHIPMENT, $parameters, $types));
    }

    public function countExpiredReadAttempts(\DateTimeImmutable $cutoff): int
    {
        [$parameters, $types] = self::attemptParameters($cutoff);

        return self::integer($this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::ATTEMPTS . ' a WHERE ' . self::EXPIRED_ATTEMPT, $parameters, $types));
    }

    public function anonymiseShipments(\DateTimeImmutable $cutoff, int $afterId, int $limit): RetentionBatch
    {
        [$parameters, $types] = self::shipmentParameters($cutoff);

        return $this->batch(
            'SELECT id FROM ' . self::SHIPMENTS . ' WHERE ' . self::EXPIRED_SHIPMENT,
            'UPDATE ' . self::SHIPMENTS . ' SET ' . self::ANONYMISE_SHIPMENT
            . ' WHERE ' . self::EXPIRED_SHIPMENT,
            $parameters,
            $types,
            $afterId,
            $limit,
        );
    }

    public function deleteReadAttempts(\DateTimeImmutable $cutoff, int $afterId, int $limit): RetentionBatch
    {
        [$parameters, $types] = self::attemptParameters($cutoff);

        // The "DELETE a FROM" form allows the alias the shared condition uses; the id list bounds the batch.
        return $this->batch(
            'SELECT a.id FROM ' . self::ATTEMPTS . ' a WHERE ' . self::EXPIRED_ATTEMPT,
            'DELETE a FROM ' . self::ATTEMPTS . ' a WHERE ' . self::EXPIRED_ATTEMPT,
            $parameters,
            $types,
            $afterId,
            $limit,
            'a.',
        );
    }

    /**
     * One keyset batch: the ids after $afterId, then the write restricted to those ids, in one transaction.
     *
     * @param array<string, mixed>              $parameters
     * @param array<string, ArrayParameterType> $types
     */
    private function batch(string $select, string $write, array $parameters, array $types, int $afterId, int $limit, string $alias = ''): RetentionBatch
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The batch limit must be at least 1.');
        }

        return $this->connection->transactional(function (Connection $connection) use ($select, $write, $parameters, $types, $afterId, $limit, $alias): RetentionBatch {
            $ids = array_map(
                self::integer(...),
                $connection->fetchFirstColumn(
                    $select . ' AND ' . $alias . 'id > :after ORDER BY ' . $alias . 'id LIMIT ' . $limit,
                    $parameters + ['after' => $afterId],
                    $types,
                ),
            );
            if ([] === $ids) {
                return new RetentionBatch(0, 0, $afterId);
            }

            $changed = $connection->executeStatement(
                $write . ' AND ' . $alias . 'id IN (:ids)',
                $parameters + ['ids' => $ids],
                $types + ['ids' => ArrayParameterType::INTEGER],
            );

            return new RetentionBatch(count($ids), (int) $changed, max($ids));
        });
    }

    /**
     * @return array{array<string, mixed>, array<string, ArrayParameterType>}
     */
    private static function shipmentParameters(\DateTimeImmutable $cutoff): array
    {
        return [
            [
                'cutoff' => self::stored($cutoff),
                'cancelled' => PolkurierShipmentInterface::STATE_CANCELLED,
                'created' => PolkurierShipmentInterface::STATE_CREATED,
                'draft' => PolkurierShipmentInterface::STATE_DRAFT,
                'remote_cancelled' => PolkurierOrderStatus::Cancelled->value,
                'final_codes' => [
                    PolkurierOrderStatus::Delivered->value,
                    PolkurierOrderStatus::Returned->value,
                    PolkurierOrderStatus::Cancelled->value,
                ],
            ],
            ['final_codes' => ArrayParameterType::STRING],
        ];
    }

    /**
     * @return array{array<string, mixed>, array<string, ArrayParameterType>}
     */
    private static function attemptParameters(\DateTimeImmutable $cutoff): array
    {
        return [
            [
                'cutoff' => self::stored($cutoff),
                'read_operations' => [
                    AttemptOperation::StatusSync->value,
                    AttemptOperation::GetOrders->value,
                    AttemptOperation::GetLabel->value,
                    AttemptOperation::GetProtocol->value,
                ],
                'open_states' => [
                    PolkurierShipmentInterface::STATE_SUBMITTING,
                    PolkurierShipmentInterface::STATE_UNKNOWN,
                    PolkurierShipmentInterface::STATE_CANCELLING,
                    PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN,
                ],
            ],
            ['read_operations' => ArrayParameterType::STRING, 'open_states' => ArrayParameterType::STRING],
        ];
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : 0;
    }

    private static function stored(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATE_FORMAT);
    }
}
