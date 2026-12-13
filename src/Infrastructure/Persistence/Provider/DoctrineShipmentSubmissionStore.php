<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\BankAccountSignal;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\BankAccountSignalKind;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\BankAccountVerificationAttempt;
use Polkurier\SyliusPlugin\Application\Cancellation\CancellationChoice;
use Polkurier\SyliusPlugin\Application\Cancellation\CancellationClaim;
use Polkurier\SyliusPlugin\Application\Cancellation\CancellationResolution;
use Polkurier\SyliusPlugin\Application\Cancellation\CancelledOrder;
use Polkurier\SyliusPlugin\Application\Cancellation\RemoteCancellationAcknowledgement;
use Polkurier\SyliusPlugin\Application\Label\LabelFetchAttempt;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerificationStore;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrder;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentStatusStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncBacklogReader;
use Polkurier\SyliusPlugin\Application\Status\DueStatusCheck;
use Polkurier\SyliusPlugin\Application\Status\ShipmentStatusSnapshot;
use Polkurier\SyliusPlugin\Application\Status\StatusCheckFailure;
use Polkurier\SyliusPlugin\Application\Status\StatusObservation;
use Polkurier\SyliusPlugin\Application\Status\StatusPollingPolicy;
use Polkurier\SyliusPlugin\Application\Status\StatusRefreshAttempt;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncBacklog;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\AttemptRecord;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\DetachedOrders;
use Polkurier\SyliusPlugin\Application\Submission\DetachRecord;
use Polkurier\SyliusPlugin\Application\Submission\ReconciliationAttempt;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseRecord;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionClaim;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionLookup;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * ShipmentSubmissionStore and ShipmentCancellationStore over `polkurier_shipment` and
 * `polkurier_shipment_attempt` (ADR-0013, R6 and R6b).
 *
 * Infrastructure adapter of the `create_order` intent record. Like DoctrineShipmentDraftStore it uses
 * conditional SQL on the DBAL connection instead of an ORM flush, so a lost race never closes the
 * EntityManager: the database is the arbiter of "one active attempt per shipment" through the unique
 * (shipment_id, active_marker) index, the `state` and `version` conditions of the UPDATEs and the
 * unique external_order_id; `create_order` attempt rows carry unique_marker = 1, so an attempt id is sent at
 * most once while its `get_orders` checks and `release` row (marker NULL) may repeat it. Reconciliation and
 * release (S3) lock the `unknown` (or stale `submitting`) row with SELECT ... FOR UPDATE before writing.
 * Every public write is one transaction (a savepoint when nested, as in the tests) that changes the
 * shipment row and its attempt rows together, so they never disagree. Only
 * identity, state and the safe error taxonomy are stored: no request or response body, API text or
 * credential (the frozen request in `request_snapshot` is the one deliberate exception, D10).
 * Exception messages carry no shipment data.
 *
 * Cancellation (R6b) follows the same pattern: begin() moves the `created` row to `cancelling` with a
 * `pending` `cancel_order` attempt (unique_marker NULL, so one order may be cancelled several times after a
 * "still active" outcome); every later write locks the row with SELECT ... FOR UPDATE under its state guard.
 * A confirmed cancellation copies the order into an inactive `cancelled` history row (without the frozen
 * request), returns the active row to `draft` keeping the overrides and re-points the attempt rows of that
 * external_order_id to the history row, in one transaction; the active row's external_order_id is cleared
 * before the history row takes it over, so the unique index never sees it twice.
 *
 * Tolerant reads: a row whose stored enum value is unknown (written by a newer plugin version or outside
 * it) is reported by lookup() as blocked, and such an attempt is skipped by attemptsOf() (lastAttempt() returns
 * null for it), instead of failing the page. A blocked row cannot allow a second order: claim() still hits the unique active row.
 *
 * Status snapshot (R8, ADR-0016): ShipmentStatusStore writes the status columns of the `created` row of one order
 * (slot or detached) with one conditional UPDATE that leaves `version` and `updated_at` alone, so a status write between loading the page
 * and "Cancel" is no conflict. markCreated() and markReconciled() schedule the first check; a return to draft
 * clears the columns and a history row keeps the last status without a next check.
 *
 * Detached orders (ADR-0024): a shipment may hold, besides its active row (the slot), inactive rows of earlier orders
 * that are still live (`created`, `cancelling`, `cancel_unknown`). Every write on one order (cancellation, status,
 * label audit) therefore addresses its row by (shipment_id, external_order_id) and its state, without the active
 * marker: external_order_id is unique, so the pair names exactly one row. lookupOrder() reads such a row,
 * detachedOrdersOf() lists them. A detached order that gets cancelled becomes `cancelled` on its own row (the shape of
 * a history row); the slot is left alone. The claim, settle and reconciliation paths keep the marker condition: they
 * act on the slot only.
 * detach() creates such rows: it locks the slot's `created` order by (shipment, external_order_id, version), copies it
 * with its frozen request and next status check into a new inactive row, returns the slot to `draft` and re-points the
 * order's attempts, sharing that move with the cancellation (splitOffSlotOrder()); a `detach` attempt row is the audit.
 *
 * Payout account verification (W3, ADR-0021): BankAccountVerificationStore reads the latest bank-account refusal of
 * `create_order` or successful verification from the attempt rows and records each verification call as a
 * `verify_bank_account` row (unique_marker NULL), so no table of its own is needed.
 *
 * @internal
 */
final class DoctrineShipmentSubmissionStore implements ShipmentSubmissionStore, ShipmentCancellationStore, ShipmentLabelStore, ShipmentStatusStore, StatusSyncBacklogReader, BankAccountVerificationStore
{
    private const TABLE = 'polkurier_shipment';

    private const ATTEMPTS = 'polkurier_shipment_attempt';

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /** Columns written by claim() and cleared by returnToDraft() and release(). */
    private const SUBMISSION_COLUMNS = [
        'environment', 'service_code', 'request_snapshot', 'request_fingerprint', 'external_application_id',
        'external_order_id', 'correlation_id', 'simulated', 'submitted_at', 'resolved_at',
    ];

    /** Columns of an attempt row read back into an AttemptRecord. */
    private const ATTEMPT_SELECT = 'id, operation, environment, host, external_application_id, external_order_id, correlation_id,'
        . ' result, error_category, api_error_code, api_status_code, refusal_reason, field_paths, request_sent, may_have_been_applied, simulated,'
        . ' admin_user_id, started_at, finished_at, account_key';

    /** Columns filled from the API's answer by markCreated() and cleared by returnToDraft(). */
    private const ORDER_COLUMNS = [
        'order_number', 'waybills', 'tracking_url', 'shipment_code', 'consign_id', 'net_price_minor',
        'gross_price_minor', 'unpaid_amount_minor', 'is_paid',
    ];

    /** Cancellation columns (R6b): cleared when the active row returns to draft or to `created`. */
    private const CANCELLATION_COLUMNS = ['cancel_requested_at', 'cancelled_at'];

    /**
     * Draft columns the detach clears on the slot (ADR-0024 H5): parcels and shipment type, cash on delivery with its
     * payout account, insurance and the chosen pickup day belong to the detached order; the sender, recipient, point,
     * service, label address, additional services, carrier fields, description and the choice whether to order a
     * courier (`no_courier_order`) stay for the additional order.
     */
    private const DETACH_CLEARED_DRAFT_COLUMNS = [
        'shipment_type', 'parcels', 'cod_enabled', 'cod_amount_minor', 'cod_settlement', 'cod_return', 'cod_bank_account_id',
        'insurance_minor', 'pickup_date', 'pickup_time_from', 'pickup_time_to', 'pickup_fingerprint',
    ];

    /** Status snapshot columns (R8): cleared when the active row returns to draft, copied to a history row. */
    private const STATUS_COLUMNS = [
        'polkurier_status_code', 'polkurier_status_date', 'delivered_at', 'status_checked_at', 'status_changed_at',
        'status_next_check_at', 'status_failures', 'status_error',
    ];

    /** Columns of a shipment row read back into a ShipmentRecord (besides STATUS_COLUMNS). */
    private const RECORD_SELECT = 'state, version, environment, service_code, request_snapshot, request_fingerprint, external_application_id,'
        . ' external_order_id, correlation_id, simulated, submitted_at, resolved_at, order_number, waybills, tracking_url, shipment_code,'
        . ' consign_id, net_price_minor, gross_price_minor, unpaid_amount_minor, is_paid, cancel_requested_at, refusal_text';

    /** States a readable active row past `draft` may have. */
    private const SLOT_STATES = [
        PolkurierShipmentInterface::STATE_SUBMITTING,
        PolkurierShipmentInterface::STATE_CREATED,
        PolkurierShipmentInterface::STATE_UNKNOWN,
        PolkurierShipmentInterface::STATE_CANCELLING,
        PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN,
    ];

    /** States a readable detached order may have (ADR-0024 invariant 3): only a created order is ever detached. */
    private const DETACHED_STATES = [
        PolkurierShipmentInterface::STATE_CREATED,
        PolkurierShipmentInterface::STATE_CANCELLING,
        PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN,
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function claim(SubmissionClaim $claim): void
    {
        $submission = [
            'environment' => $claim->environment->value,
            'service_code' => $claim->serviceCode,
            'request_snapshot' => json_encode($claim->requestSnapshot, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            'request_fingerprint' => $claim->requestFingerprint,
            'external_application_id' => $claim->identity->applicationId,
            'external_order_id' => $claim->identity->orderId,
            'correlation_id' => $claim->correlationId,
            'simulated' => (int) $claim->simulated,
            'submitted_at' => $claim->now->format(self::DATE_FORMAT),
            'resolved_at' => null,
            'refusal_text' => null,
        ];

        try {
            $this->transactional(function () use ($claim, $submission): void {
                $rowId = null === $claim->expectedVersion
                    ? $this->insertSubmittingRow($claim, $submission)
                    : $this->moveDraftToSubmitting($claim, $submission);

                $this->connection->insert(self::ATTEMPTS, [
                    'shipment_id' => $claim->shipmentId,
                    'polkurier_shipment_id' => $rowId,
                    'operation' => AttemptOperation::CreateOrder->value,
                    'environment' => $claim->environment->value,
                    'host' => mb_substr($claim->host, 0, 255),
                    'external_application_id' => $claim->identity->applicationId,
                    'external_order_id' => $claim->identity->orderId,
                    'correlation_id' => $claim->correlationId,
                    'result' => AttemptResult::Pending->value,
                    'simulated' => (int) $claim->simulated,
                    'admin_user_id' => $claim->adminUserId,
                    'started_at' => $claim->now->format(self::DATE_FORMAT),
                    'unique_marker' => 1,
                    'account_key' => $claim->accountKey,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new SubmissionConflictException('The shipment already has an active order attempt.');
        } catch (ForeignKeyConstraintViolationException) {
            throw new SubmissionConflictException('The shipment or the admin user no longer exists.');
        }
    }

    public function markCreated(int $shipmentId, string $externalOrderId, SubmittedOrder $order, \DateTimeImmutable $now): void
    {
        $this->settle(
            $shipmentId,
            $externalOrderId,
            PolkurierShipmentInterface::STATE_CREATED,
            self::orderColumns($order) + self::firstCheck($now) + ['refusal_text' => null],
            AttemptResult::Created,
            ['request_sent' => 1],
            $now,
        );
    }

    public function markUnknown(int $shipmentId, string $externalOrderId, AttemptFailure $failure, \DateTimeImmutable $now): void
    {
        $this->settle(
            $shipmentId,
            $externalOrderId,
            PolkurierShipmentInterface::STATE_UNKNOWN,
            self::refusalTextColumn($failure),
            AttemptResult::Unknown,
            self::failureColumns($failure),
            $now,
        );
    }

    public function returnToDraft(int $shipmentId, string $externalOrderId, AttemptResult $result, AttemptFailure $failure, \DateTimeImmutable $now): void
    {
        if (AttemptResult::NotSent !== $result && AttemptResult::Rejected !== $result) {
            throw new \InvalidArgumentException('Only a not sent or rejected attempt may return the shipment to draft.');
        }

        $cleared = array_fill_keys([...self::SUBMISSION_COLUMNS, ...self::ORDER_COLUMNS], null) + self::clearedStatus() + self::refusalTextColumn($failure);

        $this->settle(
            $shipmentId,
            $externalOrderId,
            PolkurierShipmentInterface::STATE_DRAFT,
            $cleared,
            $result,
            self::failureColumns($failure),
            $now,
        );
    }

    public function find(int $shipmentId): ?ShipmentRecord
    {
        return $this->lookup($shipmentId)->record;
    }

    public function lookup(int $shipmentId): SubmissionLookup
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::RECORD_SELECT . ', ' . implode(', ', self::STATUS_COLUMNS) . ' FROM ' . self::TABLE
            . ' WHERE shipment_id = :shipment AND active_marker = 1 AND state <> :draft',
            ['shipment' => $shipmentId, 'draft' => PolkurierShipmentInterface::STATE_DRAFT],
        );
        if (false === $row) {
            return new SubmissionLookup();
        }

        $record = self::shipmentRecord($shipmentId, $row, false);

        return null === $record ? new SubmissionLookup(null, true) : new SubmissionLookup($record);
    }

    /**
     * Reads the row through the unique external_order_id; the shipment id condition keeps another shipment's order out.
     */
    public function lookupOrder(int $shipmentId, string $externalOrderId): ?ShipmentRecord
    {
        $row = $this->connection->fetchAssociative(
            'SELECT active_marker, ' . self::RECORD_SELECT . ', ' . implode(', ', self::STATUS_COLUMNS) . ' FROM ' . self::TABLE
            . ' WHERE external_order_id = :external AND shipment_id = :shipment AND state NOT IN (:draft, :cancelled)',
            [
                'external' => $externalOrderId,
                'shipment' => $shipmentId,
                'draft' => PolkurierShipmentInterface::STATE_DRAFT,
                'cancelled' => PolkurierShipmentInterface::STATE_CANCELLED,
            ],
        );

        return false === $row ? null : self::shipmentRecord($shipmentId, $row, null === $row['active_marker']);
    }

    /**
     * Reads the inactive rows that are not `cancelled` through the (shipment_id, active_marker) index, in the order
     * they were detached.
     */
    public function detachedOrdersOf(int $shipmentId): DetachedOrders
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::RECORD_SELECT . ', ' . implode(', ', self::STATUS_COLUMNS) . ' FROM ' . self::TABLE
            . ' WHERE shipment_id = :shipment AND active_marker IS NULL AND state <> :cancelled ORDER BY id',
            ['shipment' => $shipmentId, 'cancelled' => PolkurierShipmentInterface::STATE_CANCELLED],
        );

        $orders = [];
        foreach ($rows as $row) {
            $record = self::shipmentRecord($shipmentId, $row, true);
            if (null !== $record) {
                $orders[] = $record;
            }
        }

        return new DetachedOrders($orders, \count($rows));
    }

    public function lastAttempt(int $shipmentId, string $externalOrderId, AttemptOperation $operation): ?AttemptRecord
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::ATTEMPT_SELECT . ' FROM ' . self::ATTEMPTS
            . ' WHERE operation = :operation AND external_order_id = :external AND shipment_id = :shipment ORDER BY id DESC LIMIT 1',
            ['operation' => $operation->value, 'external' => $externalOrderId, 'shipment' => $shipmentId],
        );

        // An unreadable newest row is not skipped for an older one: a stale check must not look current.
        return false === $row ? null : self::attempt($row);
    }

    public function recordReconciliation(int $shipmentId, string $externalOrderId, ReconciliationAttempt $attempt): void
    {
        if (AttemptResult::Reconciled === $attempt->result) {
            throw new \InvalidArgumentException('A found order is recorded by markReconciled().');
        }

        $this->guarded(function () use ($shipmentId, $externalOrderId, $attempt): void {
            $row = $this->lockAwaitingRow($shipmentId, $externalOrderId, $attempt->finishedAt);
            $this->insertCheck($shipmentId, $externalOrderId, $row, $attempt);
        });
    }

    public function markReconciled(int $shipmentId, string $externalOrderId, SubmittedOrder $order, ReconciliationAttempt $attempt): void
    {
        if (AttemptResult::Reconciled !== $attempt->result) {
            throw new \InvalidArgumentException('Only a Reconciled check marks the order created.');
        }

        $this->guarded(function () use ($shipmentId, $externalOrderId, $order, $attempt): void {
            $row = $this->lockAwaitingRow($shipmentId, $externalOrderId, $attempt->finishedAt);
            $at = $attempt->finishedAt->format(self::DATE_FORMAT);
            $this->updateAwaitingRow(
                $row,
                PolkurierShipmentInterface::STATE_CREATED,
                self::orderColumns($order) + ['resolved_at' => $at, 'refusal_text' => null] + self::firstCheck($attempt->finishedAt),
                $at,
            );
            $this->finishCreateAttempt($shipmentId, $externalOrderId, AttemptResult::Reconciled, $at);
            $this->insertCheck($shipmentId, $externalOrderId, $row, $attempt);
        });
    }

    public function release(int $shipmentId, string $externalOrderId, ReleaseRecord $release): void
    {
        $this->guarded(function () use ($shipmentId, $externalOrderId, $release): void {
            $row = $this->lockAwaitingRow($shipmentId, $externalOrderId, $release->at);
            $create = $this->connection->fetchAssociative(
                'SELECT environment, host, external_application_id, simulated FROM ' . self::ATTEMPTS
                . ' WHERE operation = :operation AND external_order_id = :external AND shipment_id = :shipment FOR UPDATE',
                ['operation' => AttemptOperation::CreateOrder->value, 'external' => $externalOrderId, 'shipment' => $shipmentId],
            );
            if (false === $create) {
                throw new SubmissionConflictException('The order attempt was not recorded for this shipment.');
            }

            $at = $release->at->format(self::DATE_FORMAT);
            $this->updateAwaitingRow($row, PolkurierShipmentInterface::STATE_DRAFT, array_fill_keys([...self::SUBMISSION_COLUMNS, ...self::ORDER_COLUMNS], null) + self::clearedStatus(), $at);
            $this->finishCreateAttempt($shipmentId, $externalOrderId, AttemptResult::Released, $at);
            $this->connection->insert(self::ATTEMPTS, [
                'shipment_id' => $shipmentId,
                'polkurier_shipment_id' => $row['id'],
                'operation' => AttemptOperation::Release->value,
                'environment' => $create['environment'],
                'host' => $create['host'],
                'external_application_id' => $create['external_application_id'],
                'external_order_id' => $externalOrderId,
                'correlation_id' => $release->correlationId,
                'result' => $release->basis->result()->value,
                'simulated' => $create['simulated'],
                'admin_user_id' => $release->adminUserId,
                'started_at' => $at,
                'finished_at' => $at,
                'unique_marker' => null,
                'account_key' => null,
            ]);
        });
    }

    /**
     * Locks the slot by (shipment, external_order_id, version) with the state and status guard, so a concurrent
     * detach, cancellation or status-driven acknowledgement of the same order waits for this transaction and then
     * finds the row changed.
     */
    public function detach(int $shipmentId, string $externalOrderId, int $expectedVersion, DetachRecord $detach): void
    {
        $this->guarded(function () use ($shipmentId, $externalOrderId, $expectedVersion, $detach): void {
            $row = $this->connection->fetchAssociative(
                'SELECT id, version, active_marker, ' . implode(', ', [...self::SUBMISSION_COLUMNS, ...self::ORDER_COLUMNS, ...self::CANCELLATION_COLUMNS, ...self::STATUS_COLUMNS]) . ' FROM ' . self::TABLE
                . ' WHERE shipment_id = :shipment AND external_order_id = :external AND active_marker = 1 AND state = :created AND version = :expected'
                . ' AND (polkurier_status_code IS NULL OR polkurier_status_code <> :cancelled) FOR UPDATE',
                [
                    'shipment' => $shipmentId,
                    'external' => $externalOrderId,
                    'created' => PolkurierShipmentInterface::STATE_CREATED,
                    'expected' => $expectedVersion,
                    'cancelled' => PolkurierOrderStatus::Cancelled->value,
                ],
            );
            if (false === $row) {
                throw new SubmissionConflictException('The shipment holds no created order with this external_order_id and version.');
            }
            $create = $this->connection->fetchAssociative(
                'SELECT environment, host, external_application_id, simulated FROM ' . self::ATTEMPTS
                . ' WHERE operation = :operation AND external_order_id = :external AND shipment_id = :shipment ORDER BY id DESC LIMIT 1',
                ['operation' => AttemptOperation::CreateOrder->value, 'external' => $externalOrderId, 'shipment' => $shipmentId],
            );
            if (false === $create) {
                throw new SubmissionConflictException('The order attempt was not recorded for this shipment.');
            }

            $at = $detach->at->format(self::DATE_FORMAT);
            $copyId = $this->splitOffSlotOrder(
                $shipmentId,
                $externalOrderId,
                $row,
                $at,
                PolkurierShipmentInterface::STATE_CREATED,
                array_fill_keys(self::DETACH_CLEARED_DRAFT_COLUMNS, null),
                ['cancel_requested_at' => null, 'cancelled_at' => null],
            );
            $this->connection->insert(self::ATTEMPTS, [
                'shipment_id' => $shipmentId,
                'polkurier_shipment_id' => $copyId,
                'operation' => AttemptOperation::Detach->value,
                'environment' => $create['environment'],
                'host' => $create['host'],
                'external_application_id' => $create['external_application_id'],
                'external_order_id' => $externalOrderId,
                'correlation_id' => $detach->correlationId,
                'result' => AttemptResult::Detached->value,
                'simulated' => $create['simulated'],
                'admin_user_id' => $detach->adminUserId,
                'started_at' => $at,
                'finished_at' => $at,
                'unique_marker' => null,
                'account_key' => null,
            ]);
        });
    }

    public function attemptsOf(int $shipmentId, int $limit = 20): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::ATTEMPT_SELECT . ' FROM ' . self::ATTEMPTS
            . ' WHERE shipment_id = :shipment ORDER BY started_at DESC, id DESC LIMIT ' . max(1, $limit),
            ['shipment' => $shipmentId],
        );

        return array_values(array_filter(array_map(self::attempt(...), $rows)));
    }

    public function begin(CancellationClaim $claim): void
    {
        $this->guarded(function () use ($claim): void {
            $at = $claim->now->format(self::DATE_FORMAT);
            $updated = $this->connection->executeStatement(
                'UPDATE ' . self::TABLE . ' SET state = :new_state, version = version + 1, updated_at = :at, cancel_requested_at = :at'
                . ' WHERE shipment_id = :shipment AND state = :created AND external_order_id = :external AND version = :expected',
                [
                    'new_state' => PolkurierShipmentInterface::STATE_CANCELLING,
                    'at' => $at,
                    'shipment' => $claim->shipmentId,
                    'created' => PolkurierShipmentInterface::STATE_CREATED,
                    'external' => $claim->externalOrderId,
                    'expected' => $claim->expectedVersion,
                ],
            );
            if (0 === $updated) {
                throw new SubmissionConflictException('The shipment order changed since it was loaded.');
            }

            $row = $this->connection->fetchAssociative(
                'SELECT id, external_application_id FROM ' . self::TABLE . ' WHERE external_order_id = :external AND shipment_id = :shipment',
                ['external' => $claim->externalOrderId, 'shipment' => $claim->shipmentId],
            );
            if (false === $row) {
                throw new SubmissionConflictException('The shipment order changed since it was loaded.');
            }

            $this->connection->insert(self::ATTEMPTS, [
                'shipment_id' => $claim->shipmentId,
                'polkurier_shipment_id' => self::integer($row['id']),
                'operation' => AttemptOperation::CancelOrder->value,
                'environment' => $claim->environment->value,
                'host' => mb_substr($claim->host, 0, 255),
                'external_application_id' => self::text($row['external_application_id']),
                'external_order_id' => $claim->externalOrderId,
                'correlation_id' => $claim->correlationId,
                'result' => AttemptResult::Pending->value,
                'simulated' => (int) $claim->simulated,
                'admin_user_id' => $claim->adminUserId,
                'started_at' => $at,
                'unique_marker' => null,
                'account_key' => $claim->accountKey,
            ]);
        });
    }

    public function settleCancelled(int $shipmentId, string $externalOrderId, \DateTimeImmutable $now): void
    {
        $this->guarded(function () use ($shipmentId, $externalOrderId, $now): void {
            $row = $this->lockCancellationRow($shipmentId, $externalOrderId, null);
            $at = $now->format(self::DATE_FORMAT);
            $this->finishAttempt($shipmentId, $externalOrderId, AttemptOperation::CancelOrder, AttemptResult::Cancelled, $at, [], [AttemptResult::Pending]);
            $this->moveToHistory($shipmentId, $externalOrderId, $row, $at);
        });
    }

    public function settleUnknown(int $shipmentId, string $externalOrderId, AttemptFailure $failure, \DateTimeImmutable $now): void
    {
        $this->guarded(function () use ($shipmentId, $externalOrderId, $failure, $now): void {
            $row = $this->lockCancellationRow($shipmentId, $externalOrderId, null);
            $at = $now->format(self::DATE_FORMAT);
            $this->updateAwaitingRow(self::lockedRow($row), PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN, [], $at);
            $this->finishAttempt($shipmentId, $externalOrderId, AttemptOperation::CancelOrder, AttemptResult::Unknown, $at, self::failureColumns($failure), [AttemptResult::Pending]);
        });
    }

    public function settleNotCancelled(int $shipmentId, string $externalOrderId, AttemptResult $result, AttemptFailure $failure, \DateTimeImmutable $now): void
    {
        if (AttemptResult::NotSent !== $result && AttemptResult::Rejected !== $result) {
            throw new \InvalidArgumentException('Only a not sent or rejected cancellation leaves the order created.');
        }

        $this->guarded(function () use ($shipmentId, $externalOrderId, $result, $failure, $now): void {
            $row = $this->lockCancellationRow($shipmentId, $externalOrderId, null);
            $at = $now->format(self::DATE_FORMAT);
            $this->backToCreated($row, $at);
            $this->finishAttempt($shipmentId, $externalOrderId, AttemptOperation::CancelOrder, $result, $at, self::failureColumns($failure), [AttemptResult::Pending]);
        });
    }

    public function recordCheck(int $shipmentId, string $externalOrderId, ReconciliationAttempt $attempt): void
    {
        if (AttemptResult::Reconciled === $attempt->result) {
            throw new \InvalidArgumentException('A cancellation check cannot reconcile a create attempt.');
        }

        $this->guarded(function () use ($shipmentId, $externalOrderId, $attempt): void {
            $row = $this->lockCancellationRow($shipmentId, $externalOrderId, $attempt->finishedAt);
            $at = $attempt->finishedAt->format(self::DATE_FORMAT);
            $this->insertCheck($shipmentId, $externalOrderId, self::lockedRow($row), $attempt);

            if (AttemptResult::FoundCancelled === $attempt->result) {
                $this->finishOpenCancelAttempt($shipmentId, $externalOrderId, AttemptResult::Cancelled, $at);
                $this->moveToHistory($shipmentId, $externalOrderId, $row, $at);
            } elseif (AttemptResult::StillActive === $attempt->result) {
                $this->finishOpenCancelAttempt($shipmentId, $externalOrderId, AttemptResult::StillActive, $at);
                $this->backToCreated($row, $at);
            }
        });
    }

    public function recordLabelFetch(int $shipmentId, string $externalOrderId, LabelFetchAttempt $attempt): void
    {
        $this->guarded(function () use ($shipmentId, $externalOrderId, $attempt): void {
            // A locking read sees a concurrent move to history committed: the order is then found on the history row.
            $row = $this->connection->fetchAssociative(
                'SELECT id, external_application_id FROM ' . self::TABLE
                . ' WHERE shipment_id = :shipment AND external_order_id = :external ORDER BY id DESC LIMIT 1 FOR UPDATE',
                ['shipment' => $shipmentId, 'external' => $externalOrderId],
            );
            if (false === $row) {
                throw new SubmissionConflictException('The shipment has no order with this external_order_id.');
            }

            $this->connection->insert(self::ATTEMPTS, [
                'shipment_id' => $shipmentId,
                'polkurier_shipment_id' => self::integer($row['id']),
                'operation' => AttemptOperation::GetLabel->value,
                'environment' => $attempt->environment->value,
                'host' => mb_substr($attempt->host, 0, 255),
                'external_application_id' => self::text($row['external_application_id']),
                'external_order_id' => $externalOrderId,
                'correlation_id' => $attempt->correlationId,
                'result' => $attempt->result->value,
                'simulated' => (int) $attempt->simulated,
                'admin_user_id' => $attempt->adminUserId,
                'started_at' => $attempt->startedAt->format(self::DATE_FORMAT),
                'finished_at' => $attempt->finishedAt->format(self::DATE_FORMAT),
                'unique_marker' => null,
                'account_key' => $attempt->accountKey,
            ] + (null === $attempt->failure ? [] : self::failureColumns($attempt->failure)));
        });
    }

    /**
     * Reads the latest settled `create_order` attempt or successful verification of the shipment with one indexed
     * SELECT; a pending `create_order` and a failed verification are not candidates.
     */
    public function latestSignal(int $shipmentId): ?BankAccountSignal
    {
        $row = $this->connection->fetchAssociative(
            'SELECT operation, api_error_code, account_key, started_at, finished_at FROM ' . self::ATTEMPTS
            . ' WHERE shipment_id = :shipment AND ((operation = :create AND result <> :pending) OR (operation = :verify AND result = :verified))'
            . ' ORDER BY started_at DESC, id DESC LIMIT 1',
            [
                'shipment' => $shipmentId,
                'create' => AttemptOperation::CreateOrder->value,
                'pending' => AttemptResult::Pending->value,
                'verify' => AttemptOperation::VerifyBankAccount->value,
                'verified' => AttemptResult::Verified->value,
            ],
        );
        if (false === $row) {
            return null;
        }

        $kind = AttemptOperation::VerifyBankAccount->value === $row['operation']
            ? BankAccountSignalKind::Verified
            : (is_string($row['api_error_code']) ? BankAccountSignalKind::tryFrom($row['api_error_code']) : null);
        $at = self::date($row['finished_at']) ?? self::date($row['started_at']);
        if (null === $kind || null === $at) {
            return null;
        }

        return new BankAccountSignal($kind, is_string($row['account_key']) ? $row['account_key'] : null, $at);
    }

    /**
     * Records one verification call as a `verify_bank_account` row that takes the order identity (external ids,
     * `polkurier_shipment_id`) from the latest `create_order` row of the shipment, the one that was refused.
     *
     * @throws SubmissionConflictException when the shipment has no `create_order` row or the shipment/admin is gone
     */
    public function record(int $shipmentId, BankAccountVerificationAttempt $attempt): void
    {
        $this->guarded(function () use ($shipmentId, $attempt): void {
            $create = $this->connection->fetchAssociative(
                'SELECT polkurier_shipment_id, external_application_id, external_order_id FROM ' . self::ATTEMPTS
                . ' WHERE shipment_id = :shipment AND operation = :create ORDER BY id DESC LIMIT 1',
                ['shipment' => $shipmentId, 'create' => AttemptOperation::CreateOrder->value],
            );
            if (false === $create) {
                throw new SubmissionConflictException('The shipment has no order attempt to verify the account for.');
            }

            $this->connection->insert(self::ATTEMPTS, [
                'shipment_id' => $shipmentId,
                'polkurier_shipment_id' => self::integerOrNull($create['polkurier_shipment_id']),
                'operation' => AttemptOperation::VerifyBankAccount->value,
                'environment' => $attempt->environment->value,
                'host' => mb_substr($attempt->host, 0, 255),
                'external_application_id' => self::text($create['external_application_id']),
                'external_order_id' => self::text($create['external_order_id']),
                'correlation_id' => $attempt->correlationId,
                'result' => $attempt->result->value,
                'simulated' => (int) $attempt->simulated,
                'admin_user_id' => $attempt->adminUserId,
                'started_at' => $attempt->startedAt->format(self::DATE_FORMAT),
                'finished_at' => $attempt->finishedAt->format(self::DATE_FORMAT),
                'unique_marker' => null,
                'account_key' => $attempt->accountKey,
            ] + (null === $attempt->failure ? [] : self::failureColumns($attempt->failure)));
        });
    }

    public function resolve(int $shipmentId, string $externalOrderId, CancellationResolution $resolution): void
    {
        $this->guarded(function () use ($shipmentId, $externalOrderId, $resolution): void {
            $row = $this->lockCancellationRow($shipmentId, $externalOrderId, $resolution->at);
            $cancel = $this->connection->fetchAssociative(
                'SELECT environment, host, external_application_id, simulated FROM ' . self::ATTEMPTS
                . ' WHERE operation = :operation AND external_order_id = :external AND shipment_id = :shipment ORDER BY id DESC LIMIT 1',
                ['operation' => AttemptOperation::CancelOrder->value, 'external' => $externalOrderId, 'shipment' => $shipmentId],
            );
            if (false === $cancel) {
                throw new SubmissionConflictException('The cancellation attempt was not recorded for this shipment.');
            }

            $at = $resolution->at->format(self::DATE_FORMAT);
            $this->connection->insert(self::ATTEMPTS, [
                'shipment_id' => $shipmentId,
                'polkurier_shipment_id' => self::integer($row['id']),
                'operation' => AttemptOperation::Resolve->value,
                'environment' => $cancel['environment'],
                'host' => $cancel['host'],
                'external_application_id' => $cancel['external_application_id'],
                'external_order_id' => $externalOrderId,
                'correlation_id' => $resolution->correlationId,
                'result' => $resolution->choice->result()->value,
                'simulated' => $cancel['simulated'],
                'admin_user_id' => $resolution->adminUserId,
                'started_at' => $at,
                'finished_at' => $at,
                'unique_marker' => null,
                'account_key' => null,
            ]);

            $this->finishOpenCancelAttempt($shipmentId, $externalOrderId, $resolution->choice->result(), $at);
            if (CancellationChoice::Cancelled === $resolution->choice) {
                $this->moveToHistory($shipmentId, $externalOrderId, $row, $at);
            } else {
                $this->backToCreated($row, $at);
            }
        });
    }

    public function acknowledgeRemoteCancellation(int $shipmentId, string $externalOrderId, RemoteCancellationAcknowledgement $acknowledgement): void
    {
        $this->guarded(function () use ($shipmentId, $externalOrderId, $acknowledgement): void {
            $row = $this->lockRemotelyCancelledRow($shipmentId, $externalOrderId);
            $create = $this->connection->fetchAssociative(
                'SELECT environment, host, external_application_id, simulated FROM ' . self::ATTEMPTS
                . ' WHERE operation = :operation AND external_order_id = :external AND shipment_id = :shipment ORDER BY id DESC LIMIT 1',
                ['operation' => AttemptOperation::CreateOrder->value, 'external' => $externalOrderId, 'shipment' => $shipmentId],
            );
            if (false === $create) {
                throw new SubmissionConflictException('The order attempt was not recorded for this shipment.');
            }

            $at = $acknowledgement->at->format(self::DATE_FORMAT);
            $this->connection->insert(self::ATTEMPTS, [
                'shipment_id' => $shipmentId,
                'polkurier_shipment_id' => self::integer($row['id']),
                'operation' => AttemptOperation::Resolve->value,
                'environment' => $create['environment'],
                'host' => $create['host'],
                'external_application_id' => $create['external_application_id'],
                'external_order_id' => $externalOrderId,
                'correlation_id' => $acknowledgement->correlationId,
                'result' => AttemptResult::Cancelled->value,
                'simulated' => $create['simulated'],
                'admin_user_id' => $acknowledgement->adminUserId,
                'started_at' => $at,
                'finished_at' => $at,
                'unique_marker' => null,
                'account_key' => null,
            ]);

            $this->moveToHistory($shipmentId, $externalOrderId, $row, $at);
        });
    }

    public function cancelledOrdersOf(int $shipmentId, int $limit = 5): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT order_number, waybills, environment, service_code, simulated, submitted_at, cancelled_at, gross_price_minor FROM ' . self::TABLE
            . ' WHERE shipment_id = :shipment AND active_marker IS NULL AND state = :cancelled ORDER BY cancelled_at DESC, id DESC LIMIT ' . max(1, $limit),
            ['shipment' => $shipmentId, 'cancelled' => PolkurierShipmentInterface::STATE_CANCELLED],
        );

        $orders = [];
        foreach ($rows as $row) {
            $environment = is_string($row['environment']) ? ApiEnvironment::tryFrom($row['environment']) : null;
            $submittedAt = self::date($row['submitted_at']);
            $cancelledAt = self::date($row['cancelled_at']);
            if (null === $environment || null === $submittedAt || null === $cancelledAt || !is_string($row['order_number'])) {
                continue;
            }

            $orders[] = new CancelledOrder(
                $row['order_number'],
                self::decodeWaybills($row['waybills']),
                $environment,
                self::text($row['service_code']),
                1 === self::integerOrNull($row['simulated']),
                $submittedAt,
                $cancelledAt,
                self::integerOrNull($row['gross_price_minor']),
            );
        }

        return $orders;
    }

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
            $nextCheckAt = self::date($row['status_next_check_at']);
            if (null === $environment || null === $nextCheckAt || !is_string($row['external_order_id']) || !is_string($row['channel_code'])) {
                continue;
            }
            $due[] = new DueStatusCheck(self::integer($row['shipment_id']), $row['external_order_id'], $environment, $nextCheckAt, $row['channel_code']);
        }

        return $due;
    }

    public function measure(\DateTimeImmutable $now, bool $simulated, int $overdueAfterSeconds): StatusSyncBacklog
    {
        [$from, $parameters] = self::dueForStatusSyncFrom($now, $simulated);
        $parameters['overdue_before'] = self::stored($now->modify(sprintf('-%d seconds', $overdueAfterSeconds)));

        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS due, SUM(CASE WHEN p.status_next_check_at < :overdue_before THEN 1 ELSE 0 END) AS overdue,'
            . ' MIN(p.status_next_check_at) AS oldest' . $from,
            $parameters,
        );
        if (false === $row) {
            return new StatusSyncBacklog(0, 0, null);
        }

        return new StatusSyncBacklog(self::integerOrNull($row['due']) ?? 0, self::integerOrNull($row['overdue']) ?? 0, self::date($row['oldest']));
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
                'now' => self::stored($now),
                'created' => PolkurierShipmentInterface::STATE_CREATED,
                'simulated' => (int) $simulated,
            ],
        ];
    }

    public function recordStatus(int $shipmentId, string $externalOrderId, StatusObservation $observation, ?\DateTimeImmutable $nextCheckAt, ?StatusRefreshAttempt $audit = null): void
    {
        $at = self::stored($observation->observedAt);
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
            'status_date' => null === $observation->statusDate ? null : self::stored($observation->statusDate),
            'delivered_at' => null === $observation->deliveredAt ? null : self::stored($observation->deliveredAt),
            'next' => null === $nextCheckAt ? null : self::stored($nextCheckAt),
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

    public function recordStatusFailure(int $shipmentId, string $externalOrderId, StatusCheckFailure $failure, ?\DateTimeImmutable $nextCheckAt, ?StatusRefreshAttempt $audit = null): void
    {
        $this->updateStatus($shipmentId, $externalOrderId, [
            'status_failures = LEAST(status_failures + 1, 32767)',
            'status_error = :error',
            'status_next_check_at = :next',
        ], [
            'error' => $failure->value,
            'next' => null === $nextCheckAt ? null : self::stored($nextCheckAt),
        ], $audit);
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

        $this->guarded(function () use ($shipmentId, $externalOrderId, $assignments, $parameters, $audit): void {
            $row = $this->connection->fetchAssociative(
                'SELECT id, external_application_id FROM ' . self::TABLE
                . ' WHERE shipment_id = :shipment AND state = :created AND external_order_id = :external FOR UPDATE',
                ['shipment' => $shipmentId, 'created' => PolkurierShipmentInterface::STATE_CREATED, 'external' => $externalOrderId],
            );
            if (false === $row) {
                throw new SubmissionConflictException('The shipment has no created order with this external_order_id.');
            }

            $this->updateStatusRow($shipmentId, $externalOrderId, $assignments, $parameters);
            $this->connection->insert(self::ATTEMPTS, [
                'shipment_id' => $shipmentId,
                'polkurier_shipment_id' => self::integer($row['id']),
                'operation' => AttemptOperation::StatusSync->value,
                'environment' => $audit->environment->value,
                'host' => mb_substr($audit->host, 0, 255),
                'external_application_id' => self::text($row['external_application_id']),
                'external_order_id' => $externalOrderId,
                'correlation_id' => $audit->correlationId,
                'result' => $audit->result->value,
                'simulated' => (int) $audit->simulated,
                'admin_user_id' => $audit->adminUserId,
                'started_at' => $audit->startedAt->format(self::DATE_FORMAT),
                'finished_at' => $audit->finishedAt->format(self::DATE_FORMAT),
                'unique_marker' => null,
                'account_key' => $audit->accountKey,
            ] + (null === $audit->failure ? [] : self::failureColumns($audit->failure)));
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

    /**
     * First claim of a shipment that never had a stored draft: inserts the row already `submitting`.
     * The unique active row (or external_order_id) turns a race into a UniqueConstraintViolationException.
     *
     * @param array<string, int|string|null> $submission
     */
    private function insertSubmittingRow(SubmissionClaim $claim, array $submission): int
    {
        $this->connection->insert(self::TABLE, $submission + [
            'shipment_id' => $claim->shipmentId,
            'state' => PolkurierShipmentInterface::STATE_SUBMITTING,
            'active_marker' => 1,
            'version' => 1,
            'created_at' => $claim->now->format(self::DATE_FORMAT),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Claims an existing, unchanged draft row; its override columns stay as they are.
     *
     * @param array<string, int|string|null> $submission
     */
    private function moveDraftToSubmitting(SubmissionClaim $claim, array $submission): int
    {
        $assignments = ['state = :new_state', 'version = version + 1', 'updated_at = :now'];
        $parameters = [
            'new_state' => PolkurierShipmentInterface::STATE_SUBMITTING,
            'now' => $claim->now->format(self::DATE_FORMAT),
            'shipment' => $claim->shipmentId,
            'draft' => PolkurierShipmentInterface::STATE_DRAFT,
            'expected' => $claim->expectedVersion,
        ];
        foreach ($submission as $column => $value) {
            $assignments[] = $column . ' = :c_' . $column;
            $parameters['c_' . $column] = $value;
        }

        $updated = $this->connection->executeStatement(
            'UPDATE ' . self::TABLE . ' SET ' . implode(', ', $assignments)
            . ' WHERE shipment_id = :shipment AND active_marker = 1 AND state = :draft AND version = :expected',
            $parameters,
        );
        if (0 === $updated) {
            throw new SubmissionConflictException('The shipment draft changed or was claimed since it was loaded.');
        }

        $rowId = $this->connection->fetchOne(
            'SELECT id FROM ' . self::TABLE . ' WHERE shipment_id = :shipment AND active_marker = 1',
            ['shipment' => $claim->shipmentId],
        );

        return self::integer($rowId);
    }

    /**
     * Settles the attempt in one transaction: the `submitting` row of that attempt gets its new state and
     * columns, the attempt row its outcome. Either 0-row update is a conflict, which rolls both back.
     *
     * @param array<string, int|string|null> $rowColumns     extra columns of the shipment row
     * @param array<string, int|string|null> $attemptColumns extra columns of the attempt row
     */
    private function settle(
        int $shipmentId,
        string $externalOrderId,
        string $newState,
        array $rowColumns,
        AttemptResult $result,
        array $attemptColumns,
        \DateTimeImmutable $now,
    ): void {
        $at = $now->format(self::DATE_FORMAT);
        $isDraft = PolkurierShipmentInterface::STATE_DRAFT === $newState;

        $this->transactional(function () use ($shipmentId, $externalOrderId, $newState, $rowColumns, $result, $attemptColumns, $at, $isDraft): void {
            $assignments = ['state = :new_state', 'version = version + 1', 'updated_at = :at'];
            $parameters = [
                'new_state' => $newState,
                'at' => $at,
                'shipment' => $shipmentId,
                'external' => $externalOrderId,
                'submitting' => PolkurierShipmentInterface::STATE_SUBMITTING,
            ];
            if (!$isDraft) {
                $assignments[] = 'resolved_at = :at';
            }
            foreach ($rowColumns as $column => $value) {
                $assignments[] = $column . ' = :c_' . $column;
                $parameters['c_' . $column] = $value;
            }

            $updated = $this->connection->executeStatement(
                'UPDATE ' . self::TABLE . ' SET ' . implode(', ', $assignments)
                . ' WHERE shipment_id = :shipment AND active_marker = 1 AND state = :submitting AND external_order_id = :external',
                $parameters,
            );
            if (0 === $updated) {
                throw new SubmissionConflictException('The shipment is not waiting for this order attempt.');
            }

            $attemptAssignments = ['result = :result', 'finished_at = :at'];
            $attemptParameters = [
                'result' => $result->value,
                'at' => $at,
                'operation' => AttemptOperation::CreateOrder->value,
                'external' => $externalOrderId,
                'shipment' => $shipmentId,
            ];
            foreach ($attemptColumns as $column => $value) {
                $attemptAssignments[] = $column . ' = :a_' . $column;
                $attemptParameters['a_' . $column] = $value;
            }

            $recorded = $this->connection->executeStatement(
                'UPDATE ' . self::ATTEMPTS . ' SET ' . implode(', ', $attemptAssignments)
                . ' WHERE operation = :operation AND external_order_id = :external AND shipment_id = :shipment',
                $attemptParameters,
            );
            if (0 === $recorded) {
                throw new SubmissionConflictException('The order attempt was not recorded for this shipment.');
            }
        });
    }

    /**
     * Runs one write of a reconciliation or release in a transaction and turns a vanished shipment or admin
     * user (foreign key), a deadlock or a lock wait timeout into a conflict, as claim() does.
     *
     * @param \Closure(): void $write
     */
    private function guarded(\Closure $write): void
    {
        try {
            $this->transactional($write);
        } catch (ForeignKeyConstraintViolationException) {
            throw new SubmissionConflictException('The shipment or the admin user no longer exists.');
        }
    }

    /**
     * Runs a write in a transaction and turns a deadlock or a lock wait timeout (DBAL RetryableException) into a
     * conflict: the transaction was rolled back because another write holds the rows, so the caller reports
     * "busy, try again" instead of failing. Nothing is retried here, least of all a `create_order` settle. The DBAL
     * exception is not chained: its message may quote the bound values.
     *
     * @param \Closure(): void $write
     *
     * @throws SubmissionConflictException on a deadlock or a lock wait timeout
     * @throws \Throwable                   any other failure of the write, unchanged
     */
    private function transactional(\Closure $write): void
    {
        try {
            $this->connection->transactional($write);
        } catch (RetryableException) {
            throw new SubmissionConflictException('The shipment is being written by another request.');
        }
    }

    /**
     * Locks the active row a check or a release may act on: `unknown`, or `submitting` claimed at least
     * ShipmentRecord::STALE_AFTER_SECONDS before $now, with that external_order_id. Holding the row lock until
     * commit serialises a concurrent check, release or settle of the same attempt.
     *
     * @return array{id: int, version: int, external_application_id: string}
     *
     * @throws SubmissionConflictException when the row is not in such a state with that attempt
     */
    private function lockAwaitingRow(int $shipmentId, string $externalOrderId, \DateTimeImmutable $now): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, version, external_application_id FROM ' . self::TABLE
            . ' WHERE shipment_id = :shipment AND active_marker = 1 AND external_order_id = :external'
            . ' AND (state = :unknown OR (state = :submitting AND submitted_at <= :stale_before)) FOR UPDATE',
            [
                'shipment' => $shipmentId,
                'external' => $externalOrderId,
                'unknown' => PolkurierShipmentInterface::STATE_UNKNOWN,
                'submitting' => PolkurierShipmentInterface::STATE_SUBMITTING,
                'stale_before' => $now->modify(sprintf('-%d seconds', ShipmentRecord::STALE_AFTER_SECONDS))->format(self::DATE_FORMAT),
            ],
        );
        if (false === $row) {
            throw new SubmissionConflictException('The shipment is not waiting for a check of this order attempt.');
        }

        return [
            'id' => self::integer($row['id']),
            'version' => self::integer($row['version']),
            'external_application_id' => self::text($row['external_application_id']),
        ];
    }

    /**
     * Moves the locked row to its new state; the version condition makes a change since the lock impossible
     * to overwrite silently.
     *
     * @param array{id: int, version: int, external_application_id: string} $row
     * @param array<string, int|string|null>                               $columns
     */
    private function updateAwaitingRow(array $row, string $newState, array $columns, string $at): void
    {
        $assignments = ['state = :new_state', 'version = version + 1', 'updated_at = :at'];
        $parameters = ['new_state' => $newState, 'at' => $at, 'id' => $row['id'], 'version' => $row['version']];
        foreach ($columns as $column => $value) {
            $assignments[] = $column . ' = :c_' . $column;
            $parameters['c_' . $column] = $value;
        }

        $updated = $this->connection->executeStatement(
            'UPDATE ' . self::TABLE . ' SET ' . implode(', ', $assignments) . ' WHERE id = :id AND version = :version',
            $parameters,
        );
        if (0 === $updated) {
            throw new SubmissionConflictException('The shipment changed while it was being reconciled.');
        }
    }

    /**
     * Sets the final result of the `create_order` attempt (still pending or unknown); its failure taxonomy is
     * kept as the record of why the attempt needed a reconciliation.
     */
    private function finishCreateAttempt(int $shipmentId, string $externalOrderId, AttemptResult $result, string $at): void
    {
        $this->finishAttempt($shipmentId, $externalOrderId, AttemptOperation::CreateOrder, $result, $at, [], [AttemptResult::Pending, AttemptResult::Unknown]);
    }

    /**
     * Sets the result of the newest attempt of $operation for that pair whose result is one of $from (there is
     * one `create_order` row per pair, but several `cancel_order` rows may exist after "still active" outcomes).
     *
     * @param array<string, int|string|null> $columns extra columns of the attempt row (failure taxonomy)
     * @param list<AttemptResult>            $from    results the attempt may still have
     *
     * @throws SubmissionConflictException when no such attempt exists
     */
    private function finishAttempt(int $shipmentId, string $externalOrderId, AttemptOperation $operation, AttemptResult $result, string $at, array $columns, array $from): void
    {
        $assignments = ['result = :result', 'finished_at = :at'];
        $parameters = [
            'result' => $result->value,
            'at' => $at,
            'operation' => $operation->value,
            'external' => $externalOrderId,
            'shipment' => $shipmentId,
        ];
        foreach ($columns as $column => $value) {
            $assignments[] = $column . ' = :a_' . $column;
            $parameters['a_' . $column] = $value;
        }
        $placeholders = [];
        foreach ($from as $index => $allowed) {
            $placeholders[] = ':from_' . $index;
            $parameters['from_' . $index] = $allowed->value;
        }

        $updated = $this->connection->executeStatement(
            'UPDATE ' . self::ATTEMPTS . ' SET ' . implode(', ', $assignments)
            . ' WHERE operation = :operation AND external_order_id = :external AND shipment_id = :shipment AND result IN (' . implode(', ', $placeholders) . ')'
            . ' ORDER BY id DESC LIMIT 1',
            $parameters,
        );
        if (0 === $updated) {
            throw new SubmissionConflictException('The order attempt was not recorded for this shipment.');
        }
    }

    /**
     * Gives the newest `cancel_order` attempt of the pair its final result once a check or the admin decided
     * the outcome, but only while it is still `pending` or `unknown`: an attempt already settled keeps its result.
     */
    private function finishOpenCancelAttempt(int $shipmentId, string $externalOrderId, AttemptResult $result, string $at): void
    {
        $newest = $this->connection->fetchAssociative(
            'SELECT id, result FROM ' . self::ATTEMPTS
            . ' WHERE operation = :operation AND external_order_id = :external AND shipment_id = :shipment ORDER BY id DESC LIMIT 1 FOR UPDATE',
            ['operation' => AttemptOperation::CancelOrder->value, 'external' => $externalOrderId, 'shipment' => $shipmentId],
        );
        if (false === $newest || !in_array($newest['result'], [AttemptResult::Pending->value, AttemptResult::Unknown->value], true)) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE ' . self::ATTEMPTS . ' SET result = :result, finished_at = :at WHERE id = :id',
            ['result' => $result->value, 'at' => $at, 'id' => self::integer($newest['id'])],
        );
    }

    /**
     * Locks the row a cancellation write may act on (the slot or a detached order), with that external_order_id: `cancelling` of any age
     * when $staleAt is null (settling the request), otherwise `cancel_unknown` or `cancelling` requested at
     * least ShipmentRecord::STALE_AFTER_SECONDS before $staleAt (a check or the admin's resolution).
     *
     * @return array<string, mixed> the row's id, version, active marker and every submission, order, cancellation and status column
     *
     * @throws SubmissionConflictException when the row is not in such a state with that order
     */
    private function lockCancellationRow(int $shipmentId, string $externalOrderId, ?\DateTimeImmutable $staleAt): array
    {
        $parameters = [
            'shipment' => $shipmentId,
            'external' => $externalOrderId,
            'cancelling' => PolkurierShipmentInterface::STATE_CANCELLING,
        ];
        if (null === $staleAt) {
            $guard = 'state = :cancelling';
        } else {
            $guard = '(state = :cancel_unknown OR (state = :cancelling AND (cancel_requested_at IS NULL OR cancel_requested_at <= :stale_before)))';
            $parameters['cancel_unknown'] = PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN;
            $parameters['stale_before'] = $staleAt->modify(sprintf('-%d seconds', ShipmentRecord::STALE_AFTER_SECONDS))->format(self::DATE_FORMAT);
        }

        $row = $this->connection->fetchAssociative(
            'SELECT id, version, active_marker, ' . implode(', ', [...self::SUBMISSION_COLUMNS, ...self::ORDER_COLUMNS, ...self::CANCELLATION_COLUMNS, ...self::STATUS_COLUMNS]) . ' FROM ' . self::TABLE
            . ' WHERE shipment_id = :shipment AND external_order_id = :external AND ' . $guard . ' FOR UPDATE',
            $parameters,
        );
        if (false === $row) {
            throw new SubmissionConflictException('The shipment is not waiting for this cancellation.');
        }

        return $row;
    }

    /**
     * Locks the row (slot or detached order) an acknowledgement of a remote cancellation may act on: `created`, with that
     * external_order_id and the last read status code of a cancelled order.
     *
     * @return array<string, mixed> the row's id, version, active marker and every submission, order, cancellation and status column
     *
     * @throws SubmissionConflictException when the row is not in such a state with that order
     */
    private function lockRemotelyCancelledRow(int $shipmentId, string $externalOrderId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, version, active_marker, ' . implode(', ', [...self::SUBMISSION_COLUMNS, ...self::ORDER_COLUMNS, ...self::CANCELLATION_COLUMNS, ...self::STATUS_COLUMNS]) . ' FROM ' . self::TABLE
            . ' WHERE shipment_id = :shipment AND external_order_id = :external'
            . ' AND state = :created AND polkurier_status_code = :status FOR UPDATE',
            [
                'shipment' => $shipmentId,
                'external' => $externalOrderId,
                'created' => PolkurierShipmentInterface::STATE_CREATED,
                'status' => PolkurierOrderStatus::Cancelled->value,
            ],
        );
        if (false === $row) {
            throw new SubmissionConflictException('The shipment holds no remotely cancelled order with this external_order_id.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row a row locked by lockCancellationRow()
     *
     * @return array{id: int, version: int, external_application_id: string}
     */
    private static function lockedRow(array $row): array
    {
        return [
            'id' => self::integer($row['id']),
            'version' => self::integer($row['version']),
            'external_application_id' => self::text($row['external_application_id']),
        ];
    }

    /**
     * "Back to created": the order stays as it was, only the cancellation intent is cleared.
     *
     * @param array<string, mixed> $row a row locked by lockCancellationRow()
     */
    private function backToCreated(array $row, string $at): void
    {
        $this->updateAwaitingRow(self::lockedRow($row), PolkurierShipmentInterface::STATE_CREATED, array_fill_keys(self::CANCELLATION_COLUMNS, null), $at);
    }

    /**
     * "Cancelled" (G2, G3): the active row returns to `draft` with every submission, order, cancellation and
     * status column cleared (the overrides stay, as in release()), then the order is copied into a new inactive
     * `cancelled` row without the frozen request and without a next status check, and the attempts of that
     * external_order_id are re-pointed to it (splitOffSlotOrder()).
     *
     * A detached order (ADR-0024 invariant 3) is already an inactive row holding its attempts: it becomes `cancelled`
     * in place with the same shape (cancelled_at set, no frozen request, no next status check), and the slot is not
     * touched.
     *
     * @param array<string, mixed> $row a row locked by lockCancellationRow() or lockRemotelyCancelledRow()
     */
    private function moveToHistory(int $shipmentId, string $externalOrderId, array $row, string $at): void
    {
        if (null === $row['active_marker']) {
            $this->updateAwaitingRow(
                self::lockedRow($row),
                PolkurierShipmentInterface::STATE_CANCELLED,
                ['cancelled_at' => $at, 'request_snapshot' => null, 'status_next_check_at' => null],
                $at,
            );

            return;
        }

        $this->splitOffSlotOrder($shipmentId, $externalOrderId, $row, $at, PolkurierShipmentInterface::STATE_CANCELLED, [], [
            'cancel_requested_at' => $row['cancel_requested_at'],
            'cancelled_at' => $at,
            'request_snapshot' => null,
            'status_next_check_at' => null,
        ]);
    }

    /**
     * Moves the slot's order to a new inactive row, shared by the cancellation (moveToHistory()) and the detach
     * (ADR-0024): the slot returns to `draft` with every submission, order, cancellation and status column and the
     * given draft columns cleared, then the order's submission, order and status columns are copied into a new
     * inactive row in $copyState (with $copyColumns on top), and the attempts of that external_order_id are re-pointed
     * to it. The slot gives up external_order_id before the copy takes it, as the column is unique.
     *
     * @param array<string, mixed>           $row             the slot, locked with every submission, order, cancellation and status column
     * @param array<string, null>            $clearedDraft    draft columns of the slot to clear as well
     * @param array<string, mixed>           $copyColumns     columns of the copy that differ from the slot's values
     *
     * @return int id of the new inactive row
     */
    private function splitOffSlotOrder(int $shipmentId, string $externalOrderId, array $row, string $at, string $copyState, array $clearedDraft, array $copyColumns): int
    {
        $active = self::lockedRow($row);
        $this->updateAwaitingRow(
            $active,
            PolkurierShipmentInterface::STATE_DRAFT,
            array_fill_keys([...self::SUBMISSION_COLUMNS, ...self::ORDER_COLUMNS, ...self::CANCELLATION_COLUMNS], null) + self::clearedStatus() + $clearedDraft,
            $at,
        );

        $copy = [
            'shipment_id' => $shipmentId,
            'state' => $copyState,
            'active_marker' => null,
            'version' => 1,
            'created_at' => $at,
            'updated_at' => $at,
        ];
        foreach ([...self::SUBMISSION_COLUMNS, ...self::ORDER_COLUMNS, ...self::STATUS_COLUMNS] as $column) {
            $copy[$column] = $row[$column];
        }
        $copy = $copyColumns + $copy;
        $this->connection->insert(self::TABLE, $copy);
        $copyId = (int) $this->connection->lastInsertId();

        $this->connection->executeStatement(
            'UPDATE ' . self::ATTEMPTS . ' SET polkurier_shipment_id = :copy WHERE polkurier_shipment_id = :active AND external_order_id = :external',
            ['copy' => $copyId, 'active' => $active['id'], 'external' => $externalOrderId],
        );

        return $copyId;
    }

    /**
     * Adds the `get_orders` row of a check; external_application_id comes from the locked shipment row, which
     * holds the pair of the attempt checked.
     *
     * @param array{id: int, version: int, external_application_id: string} $row
     */
    private function insertCheck(int $shipmentId, string $externalOrderId, array $row, ReconciliationAttempt $attempt): void
    {
        $this->connection->insert(self::ATTEMPTS, [
            'shipment_id' => $shipmentId,
            'polkurier_shipment_id' => $row['id'],
            'operation' => AttemptOperation::GetOrders->value,
            'environment' => $attempt->environment->value,
            'host' => mb_substr($attempt->host, 0, 255),
            'external_application_id' => $row['external_application_id'],
            'external_order_id' => $externalOrderId,
            'correlation_id' => $attempt->correlationId,
            'result' => $attempt->result->value,
            'simulated' => (int) $attempt->simulated,
            'admin_user_id' => $attempt->adminUserId,
            'started_at' => $attempt->startedAt->format(self::DATE_FORMAT),
            'finished_at' => $attempt->finishedAt->format(self::DATE_FORMAT),
            'unique_marker' => null,
            'account_key' => $attempt->accountKey,
        ] + (null === $attempt->failure ? [] : self::failureColumns($attempt->failure)));
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function orderColumns(SubmittedOrder $order): array
    {
        return [
            'order_number' => $order->orderNumber,
            'waybills' => json_encode($order->waybills, \JSON_THROW_ON_ERROR),
            'tracking_url' => $order->trackingUrl,
            'shipment_code' => $order->shipmentCode,
            'consign_id' => $order->consignId,
            'net_price_minor' => $order->netPriceMinor,
            'gross_price_minor' => $order->grossPriceMinor,
            'unpaid_amount_minor' => $order->unpaidAmountMinor,
            'is_paid' => (int) $order->paid,
            'simulated' => (int) $order->simulated,
        ];
    }

    /**
     * The first automatic status check of an order created at $createdAt (R8).
     *
     * @return array<string, string>
     */
    private static function firstCheck(\DateTimeImmutable $createdAt): array
    {
        return ['status_next_check_at' => self::stored(StatusPollingPolicy::firstCheckAt($createdAt))];
    }

    /**
     * The status columns of a row that holds no order (R8).
     *
     * @return array<string, int|null>
     */
    private static function clearedStatus(): array
    {
        return ['status_failures' => 0] + array_fill_keys(self::STATUS_COLUMNS, null);
    }

    /**
     * The status snapshot of a row; an unreadable code, error or date reads as unknown (null) instead of failing.
     *
     * @param array<string, mixed> $row
     */
    private static function statusSnapshot(array $row): ShipmentStatusSnapshot
    {
        $code = $row['polkurier_status_code'];
        $failures = self::integerOrNull($row['status_failures']) ?? 0;

        return new ShipmentStatusSnapshot(
            is_string($code) && 1 === preg_match(FoundOrder::STATUS_CODE_PATTERN, $code) ? $code : null,
            self::date($row['polkurier_status_date']),
            self::date($row['delivered_at']),
            self::date($row['status_checked_at']),
            self::date($row['status_changed_at']),
            self::date($row['status_next_check_at']),
            max(0, $failures),
            is_string($row['status_error']) ? StatusCheckFailure::tryFrom($row['status_error']) : null,
        );
    }

    /**
     * A shipment row as a record, or null when it cannot be read: an unknown environment, no submission time or a state
     * outside SLOT_STATES (DETACHED_STATES for a detached row), e.g. written by a later version (E10).
     *
     * @param array<string, mixed> $row RECORD_SELECT and STATUS_COLUMNS of one row
     */
    private static function shipmentRecord(int $shipmentId, array $row, bool $detached): ?ShipmentRecord
    {
        $environment = is_string($row['environment']) ? ApiEnvironment::tryFrom($row['environment']) : null;
        $submittedAt = self::date($row['submitted_at']);
        $state = $row['state'];
        if (null === $environment || null === $submittedAt || !is_string($state) || !in_array($state, $detached ? self::DETACHED_STATES : self::SLOT_STATES, true)) {
            return null;
        }

        return new ShipmentRecord(
            $shipmentId,
            $state,
            self::integer($row['version']),
            $environment,
            self::text($row['service_code']),
            self::decodeMap($row['request_snapshot']),
            self::text($row['external_application_id']),
            self::text($row['external_order_id']),
            self::text($row['correlation_id']),
            1 === self::integerOrNull($row['simulated']),
            $submittedAt,
            self::date($row['resolved_at']),
            is_string($row['order_number']) ? $row['order_number'] : null,
            self::decodeWaybills($row['waybills']),
            is_string($row['tracking_url']) && SubmittedOrder::isHttpsUrl($row['tracking_url']) ? $row['tracking_url'] : null,
            is_string($row['shipment_code']) ? $row['shipment_code'] : null,
            is_string($row['consign_id']) ? $row['consign_id'] : null,
            self::integerOrNull($row['net_price_minor']),
            self::integerOrNull($row['gross_price_minor']),
            self::integerOrNull($row['unpaid_amount_minor']),
            null === $row['is_paid'] ? null : 1 === self::integerOrNull($row['is_paid']),
            self::date($row['cancel_requested_at']),
            self::statusSnapshot($row),
            $detached,
            is_string($row['request_fingerprint']) ? $row['request_fingerprint'] : null,
            is_string($row['refusal_text']) ? $row['refusal_text'] : null,
        );
    }

    /** A date as stored: in the application's time zone, as every date the plugin writes (API dates carry their own offset). */
    private static function stored(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATE_FORMAT);
    }

    /**
     * An attempt row as a record, or null when a stored enum value or the start time cannot be read (written
     * by a newer plugin version or outside it).
     *
     * @param array<string, mixed> $row
     */
    private static function attempt(array $row): ?AttemptRecord
    {
        $operation = is_string($row['operation']) ? AttemptOperation::tryFrom($row['operation']) : null;
        $environment = is_string($row['environment']) ? ApiEnvironment::tryFrom($row['environment']) : null;
        $result = is_string($row['result']) ? AttemptResult::tryFrom($row['result']) : null;
        $startedAt = self::date($row['started_at']);
        if (null === $operation || null === $environment || null === $result || null === $startedAt) {
            return null;
        }

        $category = is_string($row['error_category']) ? ApiErrorCategory::tryFrom($row['error_category']) : null;

        return new AttemptRecord(
            self::integer($row['id']),
            $operation,
            $environment,
            self::text($row['host']),
            self::text($row['external_application_id']),
            self::text($row['external_order_id']),
            self::text($row['correlation_id']),
            $result,
            null === $category ? null : new AttemptFailure(
                $category,
                is_string($row['api_error_code']) ? $row['api_error_code'] : null,
                self::integerOrNull($row['api_status_code']),
                self::decodeStrings($row['field_paths']),
                1 === self::integerOrNull($row['request_sent']),
                1 === self::integerOrNull($row['may_have_been_applied']),
                refusalReason: is_string($row['refusal_reason']) ? RefusalReason::tryFrom($row['refusal_reason']) : null,
            ),
            1 === self::integerOrNull($row['simulated']),
            self::integerOrNull($row['admin_user_id']),
            $startedAt,
            self::date($row['finished_at']),
            is_string($row['account_key']) ? $row['account_key'] : null,
        );
    }

    /**
     * The shipment row's refusal text (ADR-0029): the cleaned API text, cut to the column length; null when there is none.
     *
     * @return array{refusal_text: string|null}
     */
    private static function refusalTextColumn(AttemptFailure $failure): array
    {
        return ['refusal_text' => null === $failure->refusalText ? null : mb_substr($failure->refusalText, 0, 300)];
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function failureColumns(AttemptFailure $failure): array
    {
        $paths = array_slice($failure->fieldPaths, 0, AttemptFailure::MAX_FIELD_PATHS);

        return [
            'error_category' => $failure->category->value,
            'api_error_code' => null === $failure->apiErrorCode ? null : mb_substr($failure->apiErrorCode, 0, 64),
            'api_status_code' => $failure->apiStatusCode,
            'refusal_reason' => $failure->refusalReason?->value,
            'field_paths' => [] === $paths ? null : json_encode($paths, \JSON_THROW_ON_ERROR),
            'request_sent' => (int) $failure->requestSent,
            'may_have_been_applied' => (int) $failure->mayHaveBeenApplied,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeMap(mixed $stored): array
    {
        if (!is_string($stored)) {
            return [];
        }

        try {
            $map = json_decode($stored, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($map) ? $map : [];
    }

    /**
     * Waybill numbers that match the token shape, at most SubmittedOrder::MAX_WAYBILLS; anything else is dropped.
     *
     * @return list<string>
     */
    private static function decodeWaybills(mixed $stored): array
    {
        $waybills = [];
        foreach (self::decodeStrings($stored) as $waybill) {
            if (1 === preg_match(SubmittedOrder::TOKEN_PATTERN, $waybill)) {
                $waybills[] = $waybill;
            }
        }

        return array_slice($waybills, 0, SubmittedOrder::MAX_WAYBILLS);
    }

    /**
     * @return list<string> the string entries of a stored JSON list; empty for anything else
     */
    private static function decodeStrings(mixed $stored): array
    {
        if (!is_string($stored)) {
            return [];
        }

        try {
            $list = json_decode($stored, true, 3, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($list) || !array_is_list($list)) {
            return [];
        }

        return array_values(array_filter($list, is_string(...)));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private static function integerOrNull(mixed $value): ?int
    {
        return null === $value ? null : self::integer($value);
    }

    /** A column the schema declares integer, as int whatever the driver returns (int or numeric string). */
    private static function integer(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('Expected an integer column value.');
        }

        return (int) $value;
    }
}
