<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\AutoShipBacklog;

/**
 * Measures the queue of the automatic "ship" of Sylius shipments (audit PROD-18, ADR-0034).
 *
 * A single failed or refused ship changes neither the exit code of the cron nor the panel, so without this read it shows
 * in the logs only. Kept apart from AutoShipStore, so an own implementation of that port keeps working. Reads only; the
 * production implementation is DoctrineAutoShipStore, the diagnostic check AutoShipBacklogCheck reads it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface AutoShipBacklogReader
{
    /**
     * Counts the shipments that AutoShipStore::due() would list at $now, across every channel and without a limit.
     *
     * @param \DateTimeImmutable $now                 the moment the queue is measured at
     * @param int                $overdueAfterSeconds a shipment whose event is strictly more than this many seconds before $now counts as overdue
     *
     * @return AutoShipBacklog the number of due, overdue and already attempted shipments and the oldest event
     */
    public function measure(\DateTimeImmutable $now, int $overdueAfterSeconds): AutoShipBacklog;
}
