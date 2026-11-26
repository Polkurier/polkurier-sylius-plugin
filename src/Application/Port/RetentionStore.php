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
 * - deletion of attempt rows of read operations (`status_sync`, `get_orders`, `get_label`) started before the cutoff.
 *
 * Final states (the only rows ever anonymised):
 * - `cancelled` inactive history rows, by `cancelled_at`;
 * - `created` rows whose last read status is delivered (`D`), returned (`Z`) or cancelled in Polkurier (`A`) and whose
 *   automatic checks have stopped (`status_next_check_at` NULL), by `status_changed_at` (when the plugin first read that
 *   status). A row still polled, or without a status change time, is not final.
 *
 * Cancelled history rows normally hold no frozen request or override anyway: moving an order to history clears them at
 * cancellation (the override stays on the draft row, which is never touched: working data of the Sylius order). The
 * `cancelled` branch is kept for rows written before that.
 *
 * Never touched: rows in `draft`, `submitting`, `unknown`, `cancelling`, `cancel_unknown`; attempts of `create_order`,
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
