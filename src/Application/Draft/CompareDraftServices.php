<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Result\ServiceQuote;
use Polkurier\SyliusPlugin\Application\Port\Valuation;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\InvalidShipmentRequestException;
use Psr\Log\LoggerInterface;

/**
 * Use case behind the admin "compare services" action on a shipment draft (ADR-0014 W6-D7..D10): prices the draft's
 * shipment with every service the channel's active account offers, in one valuation call, and never stores the answer.
 *
 * Lives in the Application layer between the Sylius admin action, OfferedDraftServices (the candidates) and the
 * Valuation port (quoteAll()). The request is the draft's own, copied for the comparison without carrier fields and
 * pickup (ShipmentRequest::forComparison()). A draft with an error that holds for every service is not sent anywhere
 * (ShipmentDraft::isComparable()). API, configuration and wire-format failures become a sanitized report carrying the
 * correlation id of the log record; the record holds the channel, environment, service, outcome and counters, never the
 * request, the unavailability reasons or any recipient or sender data. A failed call is not retried.
 *
 * @internal
 */
final class CompareDraftServices
{
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly Valuation $valuation,
        private readonly OfferedDraftServices $offeredServices,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Prices the draft with every candidate service, or explains why it could not be compared.
     *
     * Does not throw for API, configuration or request-format failures: they are reported as
     * ServiceComparisonOutcome::Failed.
     *
     * @param ShipmentDraft $draft       draft built by PrepareShipmentDraft
     * @param string        $channelCode channel of the order, whose active profile prices the draft
     */
    public function __invoke(ShipmentDraft $draft, string $channelCode): ServiceComparisonReport
    {
        $current = $draft->request->getServiceCode();

        if (!$draft->isComparable()) {
            $report = new ServiceComparisonReport(ServiceComparisonOutcome::NotComparable, $current, null, CorrelationId::generate());
            $this->logger->info('Polkurier service comparison skipped: the draft has errors.', $this->context($report, $channelCode, $draft));

            return $report;
        }

        $candidates = $this->offeredServices->forDraft($channelCode, $draft);
        if ([] === $candidates) {
            $report = new ServiceComparisonReport(ServiceComparisonOutcome::NoCandidates, $current, null, CorrelationId::generate());
            $this->logger->info('Polkurier service comparison skipped: no service to compare.', $this->context($report, $channelCode, $draft));

            return $report;
        }

        $requestCode = '' !== $current ? $current : $this->firstCode($candidates);
        $environment = null;
        $profile = null;

        try {
            $environment = $this->profileProvider->getActiveEnvironment($channelCode);
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
            $result = $this->valuation->quoteAll($profile, $draft->request->forComparison($requestCode));
        } catch (PolkurierApiException $exception) {
            return $this->failed(
                $draft,
                $channelCode,
                $current,
                $environment,
                $profile,
                $exception->getCategory(),
                $exception->getCorrelationId(),
                $exception instanceof ConfigurationException ? $exception : null,
                $exception,
            );
        } catch (InvalidShipmentRequestException) {
            // The message names only a field, but it is not needed: nothing was sent.
            return $this->failed($draft, $channelCode, $current, $environment, $profile, ApiErrorCategory::Validation, CorrelationId::generate());
        }

        $rows = [];
        foreach ($candidates as $choice) {
            $rows[] = $this->row($choice, $result->find($choice->code), $current);
        }
        $skipped = 0;
        foreach ($result->quotes as $quote) {
            if (!isset($candidates[$quote->serviceCode])) {
                ++$skipped;
            }
        }
        usort($rows, self::compareRows(...));

        $report = new ServiceComparisonReport(
            $result->isEmpty() ? ServiceComparisonOutcome::NoValuation : ServiceComparisonOutcome::Compared,
            $current,
            $environment,
            CorrelationId::generate(),
            $rows,
            $skipped,
            $result->rejected,
            $result->simulated,
        );
        $counts = ['priced' => 0, 'unavailable' => 0, 'not_quoted' => 0];
        foreach ($rows as $row) {
            ++$counts[$row->state->value];
        }
        $this->logger->info('Polkurier service comparison answered.', $this->context($report, $channelCode, $draft, $profile) + $counts + [
            'skipped' => $skipped,
            'rejected' => $result->rejected,
        ]);

        return $report;
    }

    private function row(DraftServiceChoice $choice, ?ServiceQuote $quote, string $current): ServiceComparisonRow
    {
        $name = $choice->name;
        if ('' === $name) {
            $name = null !== $quote && '' !== $quote->serviceName ? $quote->serviceName : $choice->code;
        }
        $isCurrent = $choice->code === $current;

        if (null === $quote) {
            return new ServiceComparisonRow($choice->code, $name, $choice->pointService, ServiceComparisonRowState::NotQuoted, current: $isCurrent, default: $choice->default);
        }
        if ($quote->isPriced()) {
            return new ServiceComparisonRow(
                $choice->code,
                $name,
                $choice->pointService,
                ServiceComparisonRowState::Priced,
                $quote->netPriceMinor,
                $quote->grossPriceMinor,
                current: $isCurrent,
                default: $choice->default,
            );
        }

        return new ServiceComparisonRow(
            $choice->code,
            $name,
            $choice->pointService,
            ServiceComparisonRowState::Unavailable,
            unavailableReason: $quote->unavailableReason,
            current: $isCurrent,
            default: $choice->default,
        );
    }

    /**
     * @param array<string, DraftServiceChoice> $candidates not empty
     */
    private function firstCode(array $candidates): string
    {
        foreach ($candidates as $choice) {
            return $choice->code;
        }

        throw new \LogicException('The candidates are not empty.');
    }

    /** Priced by gross price, then unavailable, then not quoted; ties by name and code. */
    private static function compareRows(ServiceComparisonRow $a, ServiceComparisonRow $b): int
    {
        $rank = static fn (ServiceComparisonRow $row): int => match ($row->state) {
            ServiceComparisonRowState::Priced => 0,
            ServiceComparisonRowState::Unavailable => 1,
            ServiceComparisonRowState::NotQuoted => 2,
        };

        return [$rank($a), $a->grossPriceMinor ?? 0, $a->serviceName, $a->serviceCode]
            <=> [$rank($b), $b->grossPriceMinor ?? 0, $b->serviceName, $b->serviceCode];
    }

    private function failed(
        ShipmentDraft $draft,
        string $channelCode,
        string $current,
        ?ApiEnvironment $environment,
        ?ApiProfile $profile,
        ApiErrorCategory $category,
        string $correlationId,
        ?ConfigurationException $configuration = null,
        ?PolkurierApiException $exception = null,
    ): ServiceComparisonReport {
        $report = new ServiceComparisonReport(
            ServiceComparisonOutcome::Failed,
            $current,
            $environment,
            $correlationId,
            errorCategory: $category,
            configurationProblem: $configuration?->getProblem(),
        );
        $this->logger->warning('Polkurier service comparison failed.', $this->context($report, $channelCode, $draft, $profile) + [
            'api_error_code' => $exception?->getApiErrorCode(),
            'api_status_code' => $exception?->getApiStatusCode(),
        ]);

        return $report;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function context(ServiceComparisonReport $report, string $channelCode, ShipmentDraft $draft, ?ApiProfile $profile = null): array
    {
        return [
            'channel' => $channelCode,
            'environment' => $report->environment?->value,
            'host' => $profile?->getHost(),
            'service' => $report->currentServiceCode,
            'outcome' => $report->outcome->value,
            'category' => $report->errorCategory?->value,
            'problem' => $report->configurationProblem?->value,
            'simulated' => $report->simulated,
            'correlation_id' => $report->correlationId,
            'shipment_id' => $draft->shipmentId,
        ];
    }
}
