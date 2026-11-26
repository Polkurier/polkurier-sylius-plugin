<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Retention;

/**
 * Result of one batch of the retention run (R10 S6), returned by RetentionStore to PurgeRetainedData.
 *
 * The run continues after $lastId while a batch comes back full ($selected equal to the limit); keying by id
 * guarantees the loop ends even when rows selected in a batch are no longer eligible when written.
 *
 * @internal
 */
final class RetentionBatch
{
    /**
     * @param int $selected rows selected for the batch
     * @param int $changed  rows actually anonymised or deleted (at most $selected)
     * @param int $lastId   highest id selected; the next batch starts after it
     */
    public function __construct(
        public readonly int $selected,
        public readonly int $changed,
        public readonly int $lastId,
    ) {
    }
}
