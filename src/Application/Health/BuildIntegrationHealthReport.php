<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Health;

use Polkurier\SyliusPlugin\Application\Port\ApiHostGuardInspector;
use Polkurier\SyliusPlugin\Application\Port\ShipmentAttentionCounts;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Domain\Api\ApiUrl;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds the read model of the "Stan integracji" dashboard (R9 S4, ADR-0018).
 *
 * Application-layer query: combines StatusSyncHealthCheck (both transports), the newest recorded runs, the breaker
 * state of the API hosts (ApiHostGuardInspector, read without taking its lock) and the counters of orders needing
 * attention (ShipmentAttentionCounts). It makes no API call and no write. A part that cannot be read is reported as
 * unavailable and logged, never thrown, so the dashboard always renders. The counters are the only channel-scoped part.
 *
 * @internal
 */
final class BuildIntegrationHealthReport
{
    /** How many recent status runs the dashboard lists. */
    public const RECENT_RUNS = 20;

    /**
     * @param array<string, string> $defaultUrls endpoint URLs of the environments (`polkurier_sylius.default_urls`); their hosts are inspected
     * @param ApiHostGuardInspector|null $guard   null on the mock transport, which has no breaker
     */
    public function __construct(
        private readonly StatusSyncHealthCheck $statusSync,
        private readonly StatusSyncRunStore $runs,
        private readonly ShipmentAttentionCounts $counts,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly array $defaultUrls,
        private readonly ?ApiHostGuardInspector $guard = null,
    ) {
    }

    /**
     * Reads the state of the integration at this moment.
     *
     * @param string|null  $channelCode the channel to narrow the counters to; null for every channel
     * @param list<string> $extraHosts  further API hosts to inspect (for example custom hosts of channel profiles)
     *
     * @return IntegrationHealthReport the immutable report
     */
    public function build(?string $channelCode = null, array $extraHosts = []): IntegrationHealthReport
    {
        $now = $this->clock->now();

        $recentRunsAvailable = true;
        $recentRuns = [];

        try {
            $recentRuns = $this->runs->recentRuns(self::RECENT_RUNS);
        } catch (\Throwable $exception) {
            $recentRunsAvailable = false;
            $this->logger->warning('Polkurier status sync runs could not be read.', ['exception_class' => get_debug_type($exception)]);
        }

        $countersAvailable = true;
        $counters = [];

        try {
            $counters = $this->counts->countNeedingAttention($now, $channelCode);
        } catch (\Throwable $exception) {
            $countersAvailable = false;
            $this->logger->warning('Polkurier attention counters could not be read.', ['exception_class' => get_debug_type($exception)]);
        }

        return new IntegrationHealthReport(
            $now,
            $channelCode,
            $this->statusSync->check(false),
            $this->statusSync->check(true),
            $recentRuns,
            $recentRunsAvailable,
            null !== $this->guard,
            $this->hostStates($extraHosts, $now),
            $countersAvailable,
            $counters,
        );
    }

    /**
     * @param list<string> $extraHosts
     *
     * @return list<HostGuardHealth>
     */
    private function hostStates(array $extraHosts, \DateTimeImmutable $now): array
    {
        if (null === $this->guard) {
            return [];
        }

        $hosts = $extraHosts;
        foreach ($this->defaultUrls as $url) {
            $host = ApiUrl::hostOf($url);
            if (null !== $host) {
                $hosts[] = $host;
            }
        }
        $hosts = array_values(array_unique($hosts));
        sort($hosts);

        $states = [];
        foreach ($hosts as $host) {
            $state = $this->guard->inspect($host);
            $blocked = null !== $state->blockedUntil && $state->blockedUntil > $now;
            $states[] = new HostGuardHealth($host, $blocked, $blocked ? $state->blockedUntil : null, $state->consecutiveRefusals);
        }

        return $states;
    }
}
