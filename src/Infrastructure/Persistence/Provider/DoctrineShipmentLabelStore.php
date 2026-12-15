<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Label\LabelFetchAttempt;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;

/**
 * The document audit (R7, R7b): records each `get_label` or `get_protocol` call (the attempt's operation) as an attempt row of the order it fetched, on the slot, a
 * detached order or the history row the order was moved to.
 *
 * Infrastructure part of the DoctrineShipmentSubmissionStore facade, which creates it on its own connection and
 * delegates ShipmentLabelStore to it; the service container knows only the facade. Writes go through the shared
 * SubmissionTransaction and ShipmentAttemptWriter. No label content is stored.
 *
 * @internal
 */
final class DoctrineShipmentLabelStore implements ShipmentLabelStore
{
    private const TABLE = 'polkurier_shipment';

    public function __construct(
        private readonly Connection $connection,
        private readonly SubmissionTransaction $transaction,
        private readonly ShipmentAttemptWriter $attempts,
    ) {
    }

    /**
     * Records one label or protocol fetch (the operation of $attempt) on the newest row of that order, locked so a concurrent move to history is seen.
     *
     * @param int               $shipmentId      Sylius shipment id
     * @param string            $externalOrderId external order id of the fetched label
     * @param LabelFetchAttempt $attempt         the fetch to record; its operation (get_label or get_protocol) is the row's
     *
     * @throws SubmissionConflictException when the shipment has no such order or the shipment/admin is gone
     */
    public function recordLabelFetch(int $shipmentId, string $externalOrderId, LabelFetchAttempt $attempt): void
    {
        $this->transaction->guarded(function () use ($shipmentId, $externalOrderId, $attempt): void {
            // A locking read sees a concurrent move to history committed: the order is then found on the history row.
            $row = $this->connection->fetchAssociative(
                'SELECT id, external_application_id FROM ' . self::TABLE
                . ' WHERE shipment_id = :shipment AND external_order_id = :external ORDER BY id DESC LIMIT 1 FOR UPDATE',
                ['shipment' => $shipmentId, 'external' => $externalOrderId],
            );
            if (false === $row) {
                throw new SubmissionConflictException('The shipment has no order with this external_order_id.');
            }

            $this->attempts->insert(
                shipmentId: $shipmentId,
                polkurierShipmentId: RowValue::integer($row['id']),
                operation: $attempt->operation,
                environment: $attempt->environment->value,
                host: mb_substr($attempt->host, 0, 255),
                externalApplicationId: RowValue::text($row['external_application_id']),
                externalOrderId: $externalOrderId,
                correlationId: $attempt->correlationId,
                result: $attempt->result,
                simulated: (int) $attempt->simulated,
                adminUserId: $attempt->adminUserId,
                startedAt: $attempt->startedAt->format(RowValue::DATE_FORMAT),
                finishedAt: $attempt->finishedAt->format(RowValue::DATE_FORMAT),
                accountKey: $attempt->accountKey,
                failure: $attempt->failure,
            );
        });
    }
}
