<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\PickupWindows;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\InvalidShipmentRequestException;
use Psr\Log\LoggerInterface;

/**
 * Fetches the courier pickup windows of a draft (ADR-0011 P10): on the admin's explicit request, or once by itself
 * when the draft page opens without cached windows (ADR-0014 W7a).
 *
 * Application layer use case behind the "Fetch pickup windows" POST action and the pickup live card: checks that the draft needs a
 * pickup and is otherwise ready, reuses a cached answer for the same query, else asks the PickupWindows
 * port with the channel's active profile and caches the answer (a failure leaves the cache's failure marker, which
 * pauses the automatic fetch of the draft page, ADR-0014 W7a). Never throws for API or configuration
 * failures; logs channel, environment, service, outcome, day count and correlation id, never postcodes.
 *
 * @internal
 */
final class FetchPickupWindows
{
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly PickupWindows $windows,
        private readonly PickupWindowCache $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Fetches (or reuses) the pickup windows for the draft's current query.
     *
     * No call is made when the carrier list says the service needs no pickup date or hours, when the
     * effective `nocourierorder` is true (the request's pickup, else the stored choice, else the carrier
     * list default), or when the draft has errors outside the pickup, because its query could be wrong.
     * With $refresh the cached windows are not read but replaced, so a window the courier closed since
     * can disappear; a failed refresh keeps the cached windows.
     *
     * @param ShipmentDraft $draft       draft built by PrepareShipmentDraft
     * @param string        $channelCode channel of the order, whose active profile is asked
     * @param bool          $refresh     ask the API even when windows for this query are cached
     * @param bool          $automatic   true when the draft page asked by itself (ADR-0014 W7a); only logged
     *
     * @return PickupWindowsReport the outcome; API and configuration failures are a Failed report and a query the
     *                             wire format cannot carry is NotReady, never thrown
     */
    public function __invoke(ShipmentDraft $draft, string $channelCode, bool $refresh = false, bool $automatic = false): PickupWindowsReport
    {
        $serviceCode = $draft->request->getServiceCode();
        $rules = $draft->pickupRules;

        if (($rules->reported && !$rules->needsPickup()) || !$draft->ordersCourier()) {
            return $this->skipped(PickupWindowsOutcome::NotNeeded, $draft, $channelCode, $automatic);
        }
        if (!$draft->isQuotable()) {
            return $this->skipped(PickupWindowsOutcome::NotReady, $draft, $channelCode, $automatic);
        }

        $environment = null;
        $profile = null;
        $query = PickupWindowQuery::fromRequest($draft->request);

        try {
            $environment = $this->profileProvider->getActiveEnvironment($channelCode);
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
            $windows = $refresh ? null : $this->cache->find($profile, $query);
            $outcome = PickupWindowsOutcome::Cached;
            if (null === $windows) {
                $windows = $this->windows->list($profile, $query);
                $outcome = PickupWindowsOutcome::Fetched;
                $this->cache->store($profile, $query, $windows);
            }
        } catch (PolkurierApiException $exception) {
            if (null !== $profile) {
                $this->cache->markFailed($profile, $query);
            }
            $report = new PickupWindowsReport(
                PickupWindowsOutcome::Failed,
                $serviceCode,
                $environment,
                $exception->getCorrelationId(),
                null,
                $exception->getCategory(),
                $exception instanceof ConfigurationException ? $exception->getProblem() : null,
            );
            $this->logger->warning('Polkurier pickup windows fetch failed.', $this->context($report, $channelCode, $draft, $profile, $automatic) + [
                'api_error_code' => $exception->getApiErrorCode(),
                'api_status_code' => $exception->getApiStatusCode(),
            ]);

            return $report;
        } catch (InvalidShipmentRequestException) {
            // The wire format cannot carry the query (e.g. a sender postcode that is not Polish): nothing was
            // sent, so the admin fixes the draft, as for a draft with errors.
            return $this->skipped(PickupWindowsOutcome::NotReady, $draft, $channelCode, $automatic);
        }

        $report = new PickupWindowsReport($outcome, $serviceCode, $environment, CorrelationId::generate(), $windows);
        $this->logger->info('Polkurier pickup windows answered.', $this->context($report, $channelCode, $draft, $profile, $automatic));

        return $report;
    }

    private function skipped(PickupWindowsOutcome $outcome, ShipmentDraft $draft, string $channelCode, bool $automatic): PickupWindowsReport
    {
        $report = new PickupWindowsReport($outcome, $draft->request->getServiceCode(), null, CorrelationId::generate());
        $this->logger->info('Polkurier pickup windows fetch skipped.', $this->context($report, $channelCode, $draft, null, $automatic));

        return $report;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function context(PickupWindowsReport $report, string $channelCode, ShipmentDraft $draft, ?ApiProfile $profile, bool $automatic): array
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
            'days' => null !== $report->windows ? \count($report->windows->days) : null,
            'correlation_id' => $report->correlationId,
            'shipment_id' => $draft->shipmentId,
            'automatic' => $automatic,
        ];
    }
}
