<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Retention\RetentionBatch;

/**
 * Persistence side of the data retention run (R10 S6, ADR-0019 D7, audit DB-01).
 *
 * Two independent clean-ups, each counted for a dry run and executed in batches keyed by row id, every batch in its
 * own short transaction, so a large backlog never holds long locks:
 *
 * - anonymisation of Polkurier shipment rows that reached a final state before the cutoff: `request_snapshot`,
 *   `recipient_override` and its `recipient_fingerprint` become NULL, every other column (order number, waybills,
 *   prices, status, external ids) stays for audit and reconciliation. The exception is a `created` row cancelled in
 *   Polkurier (`A`): it loses only `request_snapshot`, because it stays active until an admin acknowledges the
 *   cancellation and may return to draft for a re-shipment that needs its override and fingerprint;
 * - deletion of attempt rows of read operations (`status_sync`, `get_orders`, `get_label`, `get_protocol`) started before the cutoff.
 *
 * Rows that qualify (the only ones ever anonymised), all by the cutoff:
 * - `cancelled` inactive history rows, by `cancelled_at`;
 * - `created` rows whose last read status is delivered (`D`), returned (`Z`) or cancelled in Polkurier (`A`) and that
 *   are not scheduled for a check (`status_next_check_at` NULL or overdue by more than the period), by
 *   `status_changed_at` (when the plugin first read that status). A row without a status change time does not qualify;
 * - other `created` rows (any other status code, empty or none) that are not scheduled for a check, by the last of
 *   `status_checked_at`, `resolved_at`, `submitted_at` that is set: orders nobody checks any more, also when the status
 *   cron is stopped. They lose all three columns like a delivered one;
 * - `draft` rows untouched for the period (`updated_at`, else `created_at`): only `recipient_override` and
 *   `recipient_fingerprint` become NULL, the draft itself (parcels, description, point, sender) stays and can still be
 *   shipped.
 *
 * Cancelled history rows normally hold no frozen request or override anyway: moving an order to history clears them at
 * cancellation (the override stays on the draft row until the draft itself has been untouched for the period). The
 * `cancelled` branch is kept for rows written before that.
 *
 * Never touched: rows in `submitting`, `unknown`, `cancelling`, `cancel_unknown`; attempts of `create_order`,
 * `cancel_order`, `release` and `resolve`; read attempts of an order whose Polkurier row is in `submitting`, `unknown`,
 * `cancelling` or `cancel_unknown` (the release and the cancellation check read the last `get_orders` row).
 * Each write re-checks the whole condition, so a row that changed state after it was selected is left alone.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface RetentionStore
{
    /**
     * How many shipment rows the anonymisation would change now.
     *
     * @param \DateTimeImmutable $cutoff rows that reached their final state before this instant qualify
     *
     * @return int number of rows with at least one personal-data column still set
     */
    public function countExpiredShipments(\DateTimeImmutable $cutoff): int;

    /**
     * How many attempt rows the deletion would remove now.
     *
     * @param \DateTimeImmutable $cutoff read attempts started before this instant qualify
     *
     * @return int number of deletable read attempts
     */
    public function countExpiredReadAttempts(\DateTimeImmutable $cutoff): int;

    /**
     * Anonymises the next batch of expired shipment rows with an id above $afterId, in one transaction.
     *
     * @param \DateTimeImmutable $cutoff  see countExpiredShipments()
     * @param int                $afterId the lastId of the previous batch, 0 for the first one
     * @param int                $limit   rows to select at most (at least 1)
     *
     * @return RetentionBatch rows selected, rows changed and the id to continue after
     *
     * @throws \Throwable when the database refuses the write; the batch is rolled back
     */
    public function anonymiseShipments(\DateTimeImmutable $cutoff, int $afterId, int $limit): RetentionBatch;

    /**
     * Deletes the next batch of expired read attempts with an id above $afterId, in one transaction.
     *
     * @param \DateTimeImmutable $cutoff  see countExpiredReadAttempts()
     * @param int                $afterId the lastId of the previous batch, 0 for the first one
     * @param int                $limit   rows to select at most (at least 1)
     *
     * @return RetentionBatch rows selected, rows deleted and the id to continue after
     *
     * @throws \Throwable when the database refuses the write; the batch is rolled back
     */
    public function deleteReadAttempts(\DateTimeImmutable $cutoff, int $afterId, int $limit): RetentionBatch;
}
