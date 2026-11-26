<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Status\RecordedStatusSyncRun;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncRunReport;

/**
 * Persistence of the runs of the automatic status checks (R8 S6, ADR-0016 telemetry).
 *
 * One row per run that took the run lock (completed, time limit or store failure; not a dry run, a disabled sync or
 * a run that found another in progress), so the database alone answers "does the cron run, and why did it stop".
 * Counters, codes, channel codes and API hosts only: never order data, API texts or credentials. The admin's status
 * card reads the newest run of its transport to warn when the cron has not run for a while.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface StatusSyncRunStore
{
    /** Rows older than this are deleted by record(), so the table stays small without a separate cleanup job. */
    public const RETENTION_DAYS = 30;

    /**
     * Stores a finished run and deletes the runs that finished more than RETENTION_DAYS before it.
     *
     * @param StatusSyncRunReport $report     the run's report (its stop, counters and stopped hosts and profiles)
     * @param \DateTimeImmutable  $startedAt  when the run took the lock
     * @param \DateTimeImmutable  $finishedAt when the run ended
     *
     * @throws \Throwable when the database refuses the write; the caller logs it and keeps the run's own result
     */
    public function record(StatusSyncRunReport $report, \DateTimeImmutable $startedAt, \DateTimeImmutable $finishedAt): void;

    /**
     * The newest recorded run of one transport.
     *
     * @param bool $simulated true for runs of the mock transport, false for runs against the real API
     *
     * @return RecordedStatusSyncRun|null null when no run is recorded (within the retention)
     */
    public function lastRun(bool $simulated): ?RecordedStatusSyncRun;

    /**
     * The newest recorded runs, newest first, for the "Stan integracji" dashboard (read only).
     *
     * @param int       $limit     how many runs at most; below 1 gives an empty list
     * @param bool|null $simulated true for the mock transport only, false for the real API only, null for both
     *
     * @return list<RecordedStatusSyncRun> ordered by the end of the run, newest first; rows with unreadable dates are skipped
     */
    public function recentRuns(int $limit, ?bool $simulated = null): array;
}
