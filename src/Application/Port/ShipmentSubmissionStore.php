<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\AttemptRecord;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\ReconciliationAttempt;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseRecord;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionClaim;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionLookup;

/**
 * Persistence of `create_order` attempts and of the shipment row after `draft` (R6).
 *
 * The database is the arbiter of "one active attempt per Sylius shipment": every method is one atomic
 * conditional write (state, version, attempt id), and a lost race surfaces as
 * SubmissionConflictException without breaking the caller's request. Nothing stored here contains
 * request or response bodies, API texts or credentials.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentSubmissionStore
{
    /**
     * Records the intent before sending: moves the draft row (or a new row) to `submitting` and adds a
     * `pending` attempt, in one transaction.
     *
     * @throws SubmissionConflictException when the shipment is not an unchanged draft any more
     */
    public function claim(SubmissionClaim $claim): void;

    /**
     * Records a created order: `submitting` → `created`, attempt → `created`.
     *
     * @param string $externalOrderId the attempt's external_order_id, which must still be the row's
     *
     * @throws SubmissionConflictException when the row is not `submitting` with that attempt
     */
    public function markCreated(int $shipmentId, string $externalOrderId, SubmittedOrder $order, \DateTimeImmutable $now): void;

    /**
     * Records an outcome that may have created an order: `submitting` → `unknown`, attempt → `unknown`.
     *
     * @throws SubmissionConflictException when the row is not `submitting` with that attempt
     */
    public function markUnknown(int $shipmentId, string $externalOrderId, AttemptFailure $failure, \DateTimeImmutable $now): void;

    /**
     * Records an outcome that proves no order exists: `submitting` → `draft` (submission columns
     * cleared, draft overrides kept), attempt → NotSent or Rejected.
     *
     * @param AttemptResult $result AttemptResult::NotSent or AttemptResult::Rejected
     *
     * @throws SubmissionConflictException when the row is not `submitting` with that attempt
     * @throws \InvalidArgumentException   for any other result
     */
    public function returnToDraft(int $shipmentId, string $externalOrderId, AttemptResult $result, AttemptFailure $failure, \DateTimeImmutable $now): void;

    /**
     * The active row of the shipment when it is not a draft; null for no row, a `draft` row or a row that
     * cannot be read (see lookup()).
     */
    public function find(int $shipmentId): ?ShipmentRecord;

    /**
     * The active row past `draft`, or the fact that one exists but cannot be read (R6 S3, E10), in one query.
     */
    public function lookup(int $shipmentId): SubmissionLookup;

    /**
     * The latest attempt row of the given operation for one `create_order` attempt, or null.
     *
     * Used for the host and account key of the `create_order` row and for the last reconciliation, which
     * attemptsOf()'s limit could cut off.
     */
    public function lastAttempt(int $shipmentId, string $externalOrderId, AttemptOperation $operation): ?AttemptRecord;

    /**
     * Records a reconciliation that did not find exactly one usable order: adds a `get_orders` row; the shipment
     * row is not changed. Allowed only while the row is `unknown`, or `submitting` older than
     * ShipmentRecord::STALE_AFTER_SECONDS at $attempt->finishedAt, with that external_order_id.
     *
     * @param ReconciliationAttempt $attempt result NotFound, FoundCancelled, Ambiguous or Failed
     *
     * @throws SubmissionConflictException when the row is not in such a state with that attempt
     * @throws \InvalidArgumentException   for the Reconciled result (use markReconciled())
     */
    public function recordReconciliation(int $shipmentId, string $externalOrderId, ReconciliationAttempt $attempt): void;

    /**
     * Records a reconciliation that found the order: the row → `created` with the order's data (resolved_at
     * set), the `create_order` attempt → Reconciled and a `get_orders` row with result Reconciled, in one
     * transaction. Same state guard as recordReconciliation().
     *
     * @param ReconciliationAttempt $attempt result Reconciled
     *
     * @throws SubmissionConflictException when the row is not in such a state with that attempt
     * @throws \InvalidArgumentException   for any other result
     */
    public function markReconciled(int $shipmentId, string $externalOrderId, SubmittedOrder $order, ReconciliationAttempt $attempt): void;

    /**
     * Releases an attempt (D16, E7): the row → `draft` with every submission column cleared and the draft
     * overrides kept, the `create_order` attempt → Released and a `release` row (environment and host copied
     * from the `create_order` row, result from the basis, admin, time), in one transaction. Same state guard as
     * recordReconciliation(), at $release->at.
     *
     * @throws SubmissionConflictException when the row is not in such a state with that attempt
     */
    public function release(int $shipmentId, string $externalOrderId, ReleaseRecord $release): void;

    /**
     * Most recent attempts of the shipment, newest first.
     *
     * @return list<AttemptRecord>
     */
    public function attemptsOf(int $shipmentId, int $limit = 20): array;
}
