<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Health\AttentionCounters;

/**
 * Read model of the Polkurier orders that need the admin's attention, for the integration health dashboard (R9 S4).
 *
 * Counts the live order rows (the shipments' slots and detached orders, ADR-0024) per channel and environment; reads only, never calls the API and never changes a row.
 * Counters and codes only: no order numbers, recipients or API texts. The production implementation is
 * DoctrineShipmentAttentionCounts, the dashboard use case BuildIntegrationHealthReport reads it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentAttentionCounts
{
    /**
     * Counts, per channel and environment, the live rows that need attention at $now. Overdue status checks count the
     * rows of the active transport only (the rows the status sync cron handles); the other counters cover both.
     *
     * @param \DateTimeImmutable $now         the moment the thresholds are measured from
     * @param string|null        $channelCode only this channel; null for every channel
     *
     * @return list<AttentionCounters> one entry per channel and environment that has at least one counted row, ordered by channel code and environment
     */
    public function countNeedingAttention(\DateTimeImmutable $now, ?string $channelCode = null): array;
}
