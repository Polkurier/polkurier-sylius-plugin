<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Psr\Log\LoggerInterface;

/**
 * Use case behind the admin "refresh carrier list" action (ADR-0008, decision 7).
 *
 * Reads the saved profile of one channel and environment, active or not (so production can be
 * prepared before switching), and stores the account's carrier list through CarrierCatalogSnapshots,
 * which makes the only, read-only `available_carriers` call. Every failure becomes a sanitized
 * CarrierCatalogRefreshReport with the correlation id of its log record; the previous snapshot is
 * never removed. Log records hold the channel, environment, counts and category, never credentials.
 *
 * @internal
 */
final class RefreshCarrierCatalog
{
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly CarrierCatalogSnapshots $snapshots,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string         $channelCode code of the channel whose saved profile is used
     * @param ApiEnvironment $environment profile to use; independent of the active environment
     */
    public function __invoke(string $channelCode, ApiEnvironment $environment): CarrierCatalogRefreshReport
    {
        try {
            $refresh = $this->snapshots->refresh($this->profileProvider->getProfile($channelCode, $environment));
        } catch (PolkurierApiException $exception) {
            $report = CarrierCatalogRefreshReport::failure(
                $channelCode,
                $environment,
                $exception->getCorrelationId(),
                $exception->getCategory(),
                $exception instanceof ConfigurationException ? $exception->getProblem() : null,
            );
            $this->logger->warning('Polkurier carrier list refresh failed.', $this->context($report) + [
                'api_error_code' => $exception->getApiErrorCode(),
                'api_status_code' => $exception->getApiStatusCode(),
            ]);

            return $report;
        } catch (CarrierCatalogStorageException) {
            $report = CarrierCatalogRefreshReport::storageFailure($channelCode, $environment, CorrelationId::generate());
            $this->logger->error('Polkurier carrier list refresh could not be stored.', $this->context($report));

            return $report;
        }

        $report = CarrierCatalogRefreshReport::success($channelCode, $environment, CorrelationId::generate(), $refresh);
        $this->logger->info('Polkurier carrier list refreshed.', $this->context($report));

        return $report;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function context(CarrierCatalogRefreshReport $report): array
    {
        return [
            'channel' => $report->channelCode,
            'environment' => $report->environment->value,
            'carriers' => $report->carrierCount,
            'rejected_entries' => $report->rejectedEntries,
            'simulated' => $report->simulated,
            'empty_list_ignored' => $report->emptyListIgnored,
            'category' => $report->errorCategory?->value,
            'problem' => $report->configurationProblem?->value,
            'storage_failed' => $report->storageFailed,
            'correlation_id' => $report->correlationId,
        ];
    }
}
