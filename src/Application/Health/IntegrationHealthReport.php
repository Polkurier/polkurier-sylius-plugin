<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Health;

use Polkurier\SyliusPlugin\Application\Status\RecordedStatusSyncRun;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealth;

/**
 * Everything the "Stan integracji" dashboard shows, read at one moment (R9 S4).
 *
 * Immutable result of BuildIntegrationHealthReport: the health of the automatic status checks per transport, the
 * newest check runs, the rate-limit state per API host and the counters of orders needing attention per channel and
 * environment. Counts, codes and hosts only: no order data, API texts or credentials. The status runs and the hosts are
 * installation-wide (a run covers every channel); only the counters belong to a channel.
 *
 * @internal
 */
final class IntegrationHealthReport
{
    /**
     * @param \DateTimeImmutable          $generatedAt        when the report was built
     * @param string|null                 $channelCode        the channel the counters were narrowed to; null for every channel
     * @param StatusSyncHealth            $realStatusSync     health of the automatic checks against the real API
     * @param StatusSyncHealth            $simulatedStatusSync health of the automatic checks of the mock transport
     * @param list<RecordedStatusSyncRun> $recentRuns         the newest runs of both transports, newest first
     * @param bool                        $hostGuardAvailable false when no breaker exists (the mock transport), so no host state is known
     * @param list<HostGuardHealth>       $hosts              breaker state per API host, ordered by host
     * @param bool                        $countersAvailable  false when the counters could not be read
     * @param list<AttentionCounters>     $counters           one entry per channel and environment with rows needing attention
     */
    public function __construct(
        public readonly \DateTimeImmutable $generatedAt,
        public readonly ?string $channelCode,
        public readonly StatusSyncHealth $realStatusSync,
        public readonly StatusSyncHealth $simulatedStatusSync,
        public readonly array $recentRuns,
        public readonly bool $hostGuardAvailable,
        public readonly array $hosts,
        public readonly bool $countersAvailable,
        public readonly array $counters,
    ) {
    }

    /**
     * The same report with the counters narrowed to one channel; runs and hosts are installation-wide and stay.
     *
     * @param string $channelCode code of the Sylius channel to keep
     */
    public function forChannel(string $channelCode): self
    {
        return new self(
            $this->generatedAt,
            $channelCode,
            $this->realStatusSync,
            $this->simulatedStatusSync,
            $this->recentRuns,
            $this->hostGuardAvailable,
            $this->hosts,
            $this->countersAvailable,
            array_values(array_filter($this->counters, static fn (AttentionCounters $row): bool => $row->channelCode === $channelCode)),
        );
    }

    /**
     * Rows needing attention in all counted channels and environments of this report.
     */
    public function attentionTotal(): int
    {
        return array_sum(array_map(static fn (AttentionCounters $row): int => $row->total(), $this->counters));
    }

    /**
     * Whether any host is blocked by its rate-limit breaker at the time of the report.
     */
    public function hasBlockedHost(): bool
    {
        foreach ($this->hosts as $host) {
            if ($host->blocked) {
                return true;
            }
        }

        return false;
    }
}
