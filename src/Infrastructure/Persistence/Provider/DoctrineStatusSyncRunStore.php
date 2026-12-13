<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Polkurier\SyliusPlugin\Application\Status\RecordedStatusSyncRun;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncRunReport;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncStop;

/**
 * StatusSyncRunStore over `polkurier_status_sync_run` (R8 S6, ADR-0016 telemetry).
 *
 * Infrastructure adapter on the DBAL connection, like the other plugin stores: an INSERT of the finished run and a
 * DELETE of the runs older than the retention, in one transaction, so the table never grows without bound and no
 * cleanup job is needed. The newest runs of one transport are read through the (simulated, finished_at) index; the
 * retention DELETE and the read across both transports scan the table, which the retention keeps small (measured
 * 2026-12-09, ADR-0018: 15 ms and 13 ms at 43 200 rows, a cron every minute). Dates are stored in the application's
 * time zone, as every other date the plugin writes. Exception messages carry no data.
 *
 * @internal
 */
final class DoctrineStatusSyncRunStore implements StatusSyncRunStore
{
    private const TABLE = 'polkurier_status_sync_run';

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function record(StatusSyncRunReport $report, \DateTimeImmutable $startedAt, \DateTimeImmutable $finishedAt): void
    {
        $this->connection->transactional(function (Connection $connection) use ($report, $startedAt, $finishedAt): void {
            $connection->insert(self::TABLE, [
                'correlation_id' => $report->correlationId,
                'simulated' => (int) $report->simulated,
                'started_at' => self::stored($startedAt),
                'finished_at' => self::stored($finishedAt),
                'stop_reason' => $report->stop->value,
                'due_count' => $report->due,
                'checked_count' => $report->checked,
                'changed_count' => $report->changed,
                'waybills_filled_count' => $report->waybillsFilled,
                'failed_count' => $report->failed,
                'skipped_count' => $report->skipped,
                'not_reached_count' => $report->notReached(),
                'stopped_hosts' => [] === $report->stoppedHosts ? null : json_encode($report->stoppedHosts, \JSON_THROW_ON_ERROR),
                'stopped_profiles' => [] === $report->stoppedProfiles ? null : json_encode($report->stoppedProfiles, \JSON_THROW_ON_ERROR),
            ]);
            $connection->executeStatement(
                'DELETE FROM ' . self::TABLE . ' WHERE finished_at < :cutoff',
                ['cutoff' => self::stored($finishedAt->modify(sprintf('-%d days', self::RETENTION_DAYS)))],
            );
        });
    }

    public function lastRun(bool $simulated): ?RecordedStatusSyncRun
    {
        return $this->recentRuns(1, $simulated)[0] ?? null;
    }

    public function recentRuns(int $limit, ?bool $simulated = null): array
    {
        if ($limit < 1) {
            return [];
        }

        $sql = 'SELECT correlation_id, simulated, started_at, finished_at, stop_reason, due_count, checked_count, failed_count, not_reached_count FROM ' . self::TABLE;
        $parameters = [];
        if (null !== $simulated) {
            $sql .= ' WHERE simulated = :simulated';
            $parameters['simulated'] = (int) $simulated;
        }

        $runs = [];
        foreach ($this->connection->fetchAllAssociative($sql . ' ORDER BY finished_at DESC, id DESC LIMIT ' . $limit, $parameters) as $row) {
            $startedAt = self::date($row['started_at']);
            $finishedAt = self::date($row['finished_at']);
            if (null === $startedAt || null === $finishedAt || !is_string($row['correlation_id'])) {
                continue;
            }

            $runs[] = new RecordedStatusSyncRun(
                $row['correlation_id'],
                (bool) $row['simulated'],
                $startedAt,
                $finishedAt,
                is_string($row['stop_reason']) ? StatusSyncStop::tryFrom($row['stop_reason']) : null,
                self::integer($row['due_count']),
                self::integer($row['checked_count']),
                self::integer($row['failed_count']),
                self::integer($row['not_reached_count']),
            );
        }

        return $runs;
    }

    private static function stored(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATE_FORMAT);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /** A column the schema declares integer, as int whatever the driver returns (int or numeric string). */
    private static function integer(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('Expected an integer column value.');
        }

        return (int) $value;
    }
}
