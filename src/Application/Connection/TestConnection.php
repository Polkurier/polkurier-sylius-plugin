<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Connection;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Application\Port\ConnectionTester;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Use case behind the admin "test connection" action (ADR-0007): checks the saved profile of one
 * channel and environment with read-only calls only.
 *
 * `heartbeat` runs first and `test_auth_api` only after it succeeded, so credentials are never
 * sent to an endpoint that does not answer like the Polkurier API. Every API or configuration
 * failure becomes a sanitized ConnectionTestReport carrying the correlation id of its log record;
 * the log record holds the channel, environment, step and category, never the login or token.
 *
 * When a ConnectionCheckStore and a clock are given (ADR-0018 D4), every outcome is also saved as the channel's
 * last result. A failed save is logged as a warning with the correlation id and never changes the returned report.
 * Both are optional so the admin action, the component and the console command, which share this class, need no change.
 *
 * @internal
 */
final class TestConnection
{
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly ConnectionTester $connectionTester,
        private readonly LoggerInterface $logger,
        private readonly ?ConnectionCheckStore $checkStore = null,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @param string         $channelCode code of the channel whose saved settings are tested
     * @param ApiEnvironment $environment profile to test; independent of the active environment
     */
    public function __invoke(string $channelCode, ApiEnvironment $environment): ConnectionTestReport
    {
        $step = ConnectionTestStep::Profile;
        $host = null;

        try {
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
            $host = $profile->getHost();

            $step = ConnectionTestStep::Heartbeat;
            $heartbeat = $this->connectionTester->ping($profile);

            $step = ConnectionTestStep::Credentials;
            $credentials = $this->connectionTester->verifyCredentials($profile);
        } catch (PolkurierApiException $exception) {
            return $this->remember($this->failed($channelCode, $environment, $step, $exception), $host);
        }

        $report = ConnectionTestReport::success(
            $channelCode,
            $environment,
            CorrelationId::generate(),
            $heartbeat->simulated || $credentials->simulated,
            $heartbeat->serverTime,
        );
        $this->logger->info('Polkurier connection test succeeded.', $this->context($report, $profile));

        return $this->remember($report, $host);
    }

    private function remember(ConnectionTestReport $report, ?string $host): ConnectionTestReport
    {
        if (null === $this->checkStore || null === $this->clock) {
            return $report;
        }

        try {
            $this->checkStore->save($report, $host, $this->clock->now());
        } catch (\Throwable) {
            // The exception message may carry SQL; log only the ids.
            $this->logger->warning('Polkurier connection test result could not be saved.', [
                'channel' => $report->channelCode,
                'environment' => $report->environment->value,
                'correlation_id' => $report->correlationId,
            ]);
        }

        return $report;
    }

    private function failed(
        string $channelCode,
        ApiEnvironment $environment,
        ConnectionTestStep $step,
        PolkurierApiException $exception,
    ): ConnectionTestReport {
        $report = ConnectionTestReport::failure(
            $channelCode,
            $environment,
            $exception->getCorrelationId(),
            $step,
            $exception->getCategory(),
            $exception instanceof ConfigurationException ? $exception->getProblem() : null,
        );
        $this->logger->warning('Polkurier connection test failed.', $this->context($report) + [
            'api_error_code' => $exception->getApiErrorCode(),
            'api_status_code' => $exception->getApiStatusCode(),
        ]);

        return $report;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function context(ConnectionTestReport $report, ?ApiProfile $profile = null): array
    {
        return [
            'channel' => $report->channelCode,
            'environment' => $report->environment->value,
            'host' => $profile?->getHost(),
            'step' => $report->failedStep?->value,
            'category' => $report->errorCategory?->value,
            'problem' => $report->configurationProblem?->value,
            'simulated' => $report->simulated,
            'correlation_id' => $report->correlationId,
        ];
    }
}
