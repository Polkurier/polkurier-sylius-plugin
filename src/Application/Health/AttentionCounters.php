<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Health;

/**
 * How many Polkurier orders of one channel and environment need the admin's attention (R9 S4).
 *
 * Immutable row of the integration health report, produced by ShipmentAttentionCounts. Counts of rows only, so it
 * carries no personal data. The counters do not overlap, except that a row can be both stopped after repeated failures
 * and counted nowhere else, so total() is the number of rows to look at.
 *
 * @internal
 */
final class AttentionCounters
{
    /**
     * @param string $channelCode         code of the Sylius channel the orders belong to
     * @param string $environment         `sandbox` or `production`, as stored on the row
     * @param int    $unknown             rows in `unknown`: the outcome of create_order is not known
     * @param int    $cancelUnknown       rows in `cancel_unknown`: the outcome of cancel_order is not known
     * @param int    $stuckSubmitting     rows in `submitting` older than the stuck threshold (a lost request)
     * @param int    $cancelledInPolkurier `created` rows whose Polkurier status is `A` (cancelled), waiting to move to history
     * @param int    $failedChecks        `created` rows whose automatic status check stopped after StatusPollingPolicy::MAX_FAILURES failures
     * @param int    $overdueChecks       `created` rows of the active transport (mock or http) whose next status check is overdue by more than the grace period
     */
    public function __construct(
        public readonly string $channelCode,
        public readonly string $environment,
        public readonly int $unknown = 0,
        public readonly int $cancelUnknown = 0,
        public readonly int $stuckSubmitting = 0,
        public readonly int $cancelledInPolkurier = 0,
        public readonly int $failedChecks = 0,
        public readonly int $overdueChecks = 0,
    ) {
    }

    /**
     * Sum of all counters: the rows to look at in this channel and environment.
     */
    public function total(): int
    {
        return $this->unknown + $this->cancelUnknown + $this->stuckSubmitting + $this->cancelledInPolkurier + $this->failedChecks + $this->overdueChecks;
    }
}
