<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * A run of the automatic status checks as StatusSyncRunStore read it back (R8 S6).
 *
 * Read model for the admin's status card: when the newest run ended, why, and its main counters. The stop is null
 * when the stored value is unknown to this plugin version (written by a newer one), so the page still renders.
 *
 * @internal
 */
final class RecordedStatusSyncRun
{
    /**
     * @param string               $correlationId correlation id of the run, the same as in its log lines
     * @param bool                 $simulated     whether the run handled the orders of the mock transport
     * @param \DateTimeImmutable   $startedAt     when the run took the lock
     * @param \DateTimeImmutable   $finishedAt    when the run ended
     * @param StatusSyncStop|null  $stop          why it ended; null for a value this version does not know
     * @param int                  $due           due orders listed
     * @param int                  $checked       checks that stored a status
     * @param int                  $failed        checks recorded as failed or deferred
     * @param int                  $notReached    listed orders the run did not get to (time limit or store failure)
     */
    public function __construct(
        public readonly string $correlationId,
        public readonly bool $simulated,
        public readonly \DateTimeImmutable $startedAt,
        public readonly \DateTimeImmutable $finishedAt,
        public readonly ?StatusSyncStop $stop,
        public readonly int $due,
        public readonly int $checked,
        public readonly int $failed,
        public readonly int $notReached = 0,
    ) {
    }
}
