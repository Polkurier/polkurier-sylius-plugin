<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationOutcome;
use Polkurier\SyliusPlugin\Application\Port\Valuation;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\InvalidShipmentRequestException;
use Psr\Log\LoggerInterface;

/**
 * Use case behind the admin "quote" action on a shipment draft (ADR-0011, decisions 4, 5 and 9):
 * prices the draft's request with the channel's active profile, once, and never stores the answer.
 *
 * Lives in the Application layer between the Sylius admin action and the Valuation port. A draft
 * that still has errors is not sent anywhere, except errors of the courier pickup alone (P10): the
 * pickup is chosen last and does not change the price. API, configuration and wire-format failures become a
 * sanitized DraftQuoteReport carrying the correlation id of the log record; the record holds the
 * channel, environment, service and outcome, never the request or any recipient or sender data. A
 * failed call is not retried.
 *
 * @internal
 */
final class QuoteShipmentDraft
{
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly Valuation $valuation,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Prices the draft, or explains why it could not be priced.
     *
     * Does not throw for API, configuration or request-format failures: they are reported as
     * DraftQuoteOutcome::Failed.
     *
     * @param ShipmentDraft $draft       draft built by PrepareShipmentDraft
     * @param string        $channelCode channel of the order, whose active profile prices the draft
     */
    public function __invoke(ShipmentDraft $draft, string $channelCode): DraftQuoteReport
    {
        $serviceCode = $draft->request->getServiceCode();

        if (!$draft->isQuotable()) {
            $report = new DraftQuoteReport(DraftQuoteOutcome::NotSendable, $serviceCode, null, CorrelationId::generate());
            $this->logger->info('Polkurier draft quote skipped: the draft has errors.', $this->context($report, $channelCode, $draft));

            return $report;
        }

        $environment = null;
        $profile = null;

        try {
            $environment = $this->profileProvider->getActiveEnvironment($channelCode);
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
            $result = $this->valuation->quote($profile, $draft->request);
        } catch (PolkurierApiException $exception) {
            return $this->failed(
                $draft,
                $channelCode,
                $environment,
                $profile,
                $exception->getCategory(),
                $exception->getCorrelationId(),
                $exception instanceof ConfigurationException ? $exception : null,
                $exception,
            );
        } catch (InvalidShipmentRequestException) {
            // The message names only a field, but it is not needed: nothing was sent.
            return $this->failed($draft, $channelCode, $environment, $profile, ApiErrorCategory::Validation, CorrelationId::generate());
        }

        $report = new DraftQuoteReport(
            match ($result->outcome) {
                ValuationOutcome::Priced => DraftQuoteOutcome::Priced,
                ValuationOutcome::CannotCarry => DraftQuoteOutcome::CannotCarry,
                ValuationOutcome::Unavailable => DraftQuoteOutcome::Unavailable,
                ValuationOutcome::NoValuation => DraftQuoteOutcome::NoValuation,
            },
            $serviceCode,
            $environment,
            CorrelationId::generate(),
            $result,
        );
        $this->logger->info('Polkurier draft quote answered.', $this->context($report, $channelCode, $draft, $profile) + [
            'net_price_minor' => $result->netPriceMinor,
            'gross_price_minor' => $result->grossPriceMinor,
        ]);

        return $report;
    }

    private function failed(
        ShipmentDraft $draft,
        string $channelCode,
        ?ApiEnvironment $environment,
        ?ApiProfile $profile,
        ApiErrorCategory $category,
        string $correlationId,
        ?ConfigurationException $configuration = null,
        ?PolkurierApiException $exception = null,
    ): DraftQuoteReport {
        $report = new DraftQuoteReport(
            DraftQuoteOutcome::Failed,
            $draft->request->getServiceCode(),
            $environment,
            $correlationId,
            null,
            $category,
            $configuration?->getProblem(),
        );
        $this->logger->warning('Polkurier draft quote failed.', $this->context($report, $channelCode, $draft, $profile) + [
            'api_error_code' => $exception?->getApiErrorCode(),
            'api_status_code' => $exception?->getApiStatusCode(),
        ]);

        return $report;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function context(DraftQuoteReport $report, string $channelCode, ShipmentDraft $draft, ?ApiProfile $profile = null): array
    {
        return [
            'channel' => $channelCode,
            'environment' => $report->environment?->value,
            'host' => $profile?->getHost(),
            'service' => $report->serviceCode,
            'outcome' => $report->outcome->value,
            'category' => $report->errorCategory?->value,
            'problem' => $report->configurationProblem?->value,
            'simulated' => $report->isSimulated(),
            'correlation_id' => $report->correlationId,
            'shipment_id' => $draft->shipmentId,
        ];
    }
}
