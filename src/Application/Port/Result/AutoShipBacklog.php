<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * How far the automatic "ship" of Sylius shipments lags behind, as AutoShipBacklogReader measured it (ADR-0034).
 *
 * Read model for the `auto_ship.backlog` diagnostic check. Covers every channel with an order state rule; counters and one
 * date only, no order data.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final readonly class AutoShipBacklog
{
    /**
     * @param int                     $due           Sylius shipments the rules would ship now
     * @param int                     $overdue       of those, the ones whose event happened longer ago than the threshold
     * @param int                     $attempted     of those due, the ones with an earlier unsuccessful attempt
     * @param \DateTimeImmutable|null $oldestEventAt the earliest event among the due shipments; null when none is due
     */
    public function __construct(
        public int $due,
        public int $overdue,
        public int $attempted,
        public ?\DateTimeImmutable $oldestEventAt,
    ) {
    }
}
