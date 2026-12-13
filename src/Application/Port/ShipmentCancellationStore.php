<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Cancellation\CancellationClaim;
use Polkurier\SyliusPlugin\Application\Cancellation\CancellationResolution;
use Polkurier\SyliusPlugin\Application\Cancellation\CancelledOrder;
use Polkurier\SyliusPlugin\Application\Cancellation\RemoteCancellationAcknowledgement;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\ReconciliationAttempt;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;

/**
 * Persistence of `cancel_order` attempts and of the cancellation states of the shipment row (R6b, ADR-0013 D4).
 *
 * Implemented by the same classes as ShipmentSubmissionStore and on the same tables; the shipment row is read
 * through ShipmentSubmissionStore::lookup() (the slot) or lookupOrder() (any live order). The database is the
 * arbiter: every method is one atomic conditional write on the row of that order (state, external_order_id and,
 * where stated, version), and a lost race surfaces as SubmissionConflictException. The row is addressed by
 * (shipment, external_order_id), so it may be the shipment's slot (the active row) or a detached order (ADR-0024).
 *
 * "Cancelled" (settleCancelled(), recordCheck() with FoundCancelled, resolve() with Cancelled,
 * acknowledgeRemoteCancellation()) always does the same,
 * in one transaction: the order's columns are copied into a new inactive row in state `cancelled` (active marker
 * NULL, cancelled_at set, no frozen request: G3), the active row returns to `draft` with every submission and
 * cancellation column cleared and the draft overrides kept (like release()), and the attempt rows of that
 * external_order_id are re-pointed to the history row. A new create attempt is then possible (G2). A detached order
 * (ADR-0024 invariant 3) becomes `cancelled` on its own row instead, with the same columns as a history row
 * (cancelled_at set, no frozen request, no next status check); the slot is not touched.
 *
 * "Back to created" (settleNotCancelled(), recordCheck() with StillActive, resolve() with StillActive) sets the row
 * to `created` and clears cancel_requested_at; the order's data stays as it was.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentCancellationStore
{
    /**
     * Records the intent before sending: `created` → `cancelling` (cancel_requested_at = claim time) and a
     * `pending` `cancel_order` attempt (environment, host, account key, correlation id, admin, simulated), in one
     * transaction.
     *
     * @throws SubmissionConflictException when the row is not `created` with that external_order_id and version
     */
    public function begin(CancellationClaim $claim): void;

    /**
     * Records the confirmed cancellation: `cancelling` → "cancelled" (see the class), attempt → Cancelled.
     *
     * @throws SubmissionConflictException when the row is not `cancelling` with that external_order_id
     */
    public function settleCancelled(int $shipmentId, string $externalOrderId, \DateTimeImmutable $now): void;

    /**
     * Records an outcome that may have cancelled the order: `cancelling` → `cancel_unknown`, attempt → Unknown.
     *
     * @throws SubmissionConflictException when the row is not `cancelling` with that external_order_id
     */
    public function settleUnknown(int $shipmentId, string $externalOrderId, AttemptFailure $failure, \DateTimeImmutable $now): void;

    /**
     * Records an outcome that proves the order was not cancelled: `cancelling` → `created`, attempt → NotSent
     * or Rejected.
     *
     * @param AttemptResult $result AttemptResult::NotSent or AttemptResult::Rejected
     *
     * @throws SubmissionConflictException when the row is not `cancelling` with that external_order_id
     * @throws \InvalidArgumentException   for any other result
     */
    public function settleNotCancelled(int $shipmentId, string $externalOrderId, AttemptResult $result, AttemptFailure $failure, \DateTimeImmutable $now): void;

    /**
     * Records a `get_orders` check of an unknown cancellation: always adds a `get_orders` row with the attempt's
     * result; FoundCancelled also does "cancelled" and StillActive also does "back to created", and either one
     * finishes the newest `cancel_order` attempt of the pair with Cancelled or StillActive (finished_at =
     * $attempt->finishedAt) when it is still Pending or Unknown; an attempt already settled keeps its result. Allowed only while the row is
     * `cancel_unknown`, or `cancelling` with cancel_requested_at older than ShipmentRecord::STALE_AFTER_SECONDS at
     * $attempt->finishedAt, with that external_order_id.
     *
     * @param ReconciliationAttempt $attempt result FoundCancelled, StillActive, NotFound, Ambiguous or Failed
     *
     * @throws SubmissionConflictException when the row is not in such a state with that external_order_id
     * @throws \InvalidArgumentException   for the Reconciled result
     */
    public function recordCheck(int $shipmentId, string $externalOrderId, ReconciliationAttempt $attempt): void;

    /**
     * Records the admin's resolution of an unknown cancellation (G7): a `resolve` row and "cancelled" or "back to
     * created", and the newest `cancel_order` attempt of the pair, when still Pending or Unknown, finished with the
     * choice's result (Cancelled or StillActive, finished_at = $resolution->at). Same state guard as recordCheck(), at $resolution->at.
     *
     * @throws SubmissionConflictException when the row is not in such a state with that external_order_id
     */
    public function resolve(int $shipmentId, string $externalOrderId, CancellationResolution $resolution): void;

    /**
     * Records the admin's acknowledgement that Polkurier reports the created order as cancelled (R8 S7, ADR-0016
     * Q2): a `resolve` row with the result Cancelled (environment, host, external_application_id and simulated
     * copied from the newest `create_order` row of the pair, account key null) and "cancelled" at
     * $acknowledgement->at. Allowed only while the order's row is `created` with that external_order_id and its last
     * read status code is `A`; the copied history row keeps the status columns.
     *
     * @throws SubmissionConflictException when the row is not in such a state, or the create attempt is missing
     */
    public function acknowledgeRemoteCancellation(int $shipmentId, string $externalOrderId, RemoteCancellationAcknowledgement $acknowledgement): void;

    /**
     * Cancelled orders of the shipment kept as history rows, newest cancellation first.
     *
     * @return list<CancelledOrder>
     */
    public function cancelledOrdersOf(int $shipmentId, int $limit = 5): array;
}
