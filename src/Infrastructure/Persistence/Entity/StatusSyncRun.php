<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

/**
 * Doctrine entity of polkurier_status_sync_run (R8 S6, ADR-0016 telemetry): one finished run of the automatic status checks.
 *
 * Persistence layer. Mapped for the schema (the index of the "newest run" query) and for read access only; the rows
 * are written and pruned by DoctrineStatusSyncRunStore through DBAL. It holds counters, the stop reason and the API
 * hosts and channel/environment pairs a run stopped, never order data. It is not a Sylius resource.
 *
 * @internal
 */
class StatusSyncRun
{
    private ?int $id = null;

    private string $correlationId = '';

    private bool $simulated = false;

    private ?\DateTimeImmutable $startedAt = null;

    private ?\DateTimeImmutable $finishedAt = null;

    private string $stopReason = '';

    private int $dueCount = 0;

    private int $checkedCount = 0;

    private int $changedCount = 0;

    private int $waybillsFilledCount = 0;

    private int $failedCount = 0;

    private int $skippedCount = 0;

    private int $notReachedCount = 0;

    /** @var array<string, string>|null API host => failure that stopped it */
    private ?array $stoppedHosts = null;

    /** @var list<string>|null "channel/environment" pairs stopped by an authentication failure */
    private ?array $stoppedProfiles = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCorrelationId(): string
    {
        return $this->correlationId;
    }

    public function isSimulated(): bool
    {
        return $this->simulated;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getStopReason(): string
    {
        return $this->stopReason;
    }

    public function getDueCount(): int
    {
        return $this->dueCount;
    }

    public function getCheckedCount(): int
    {
        return $this->checkedCount;
    }

    public function getChangedCount(): int
    {
        return $this->changedCount;
    }

    public function getWaybillsFilledCount(): int
    {
        return $this->waybillsFilledCount;
    }

    public function getFailedCount(): int
    {
        return $this->failedCount;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }

    public function getNotReachedCount(): int
    {
        return $this->notReachedCount;
    }

    /** @return array<string, string>|null */
    public function getStoppedHosts(): ?array
    {
        return $this->stoppedHosts;
    }

    /** @return list<string>|null */
    public function getStoppedProfiles(): ?array
    {
        return $this->stoppedProfiles;
    }
}
