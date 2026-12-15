<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupWindowsResult;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The pickup windows already fetched for a draft, read from the local cache only (ADR-0011 P10).
 *
 * Used by the draft page to list the windows to choose from and to decide whether its pickup card fetches them
 * by itself (ADR-0014 W7a), and by ChoosePickupWindow to check a choice; never calls the API, so rendering the
 * draft page stays free of API calls. An unconfigured channel is an expected fallback and stays silent; any other
 * failure falls back the same way but is logged as a warning with the exception class and channel only (never the
 * message, which may carry connection data).
 *
 * @internal
 */
final class AvailablePickupWindows
{
    /**
     * @param bool            $autoFetchEnabled configuration switch `polkurier_sylius.pickup_windows.auto_fetch` (PK-D3)
     * @param LoggerInterface $logger           receives a warning when the profile or the cache fails unexpectedly
     */
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly PickupWindowCache $cache,
        private readonly bool $autoFetchEnabled = true,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The cached windows of the draft and whether the draft page should fetch them by itself.
     *
     * The automatic fetch is offered only when all hold: the switch is on, no windows are cached for the draft's
     * current query, the carrier list reports that the service needs a pickup (unknown rules keep the button only,
     * PK-D4), the courier is ordered, nothing outside the pickup blocks pricing and no fetch of this account and
     * query failed in the last PickupWindowCache::FAILURE_COOLDOWN_SECONDS (PK-D5). Reads the cache at most twice
     * and never throws.
     *
     * @param ShipmentDraft $draft       draft built by PrepareShipmentDraft
     * @param string        $channelCode channel of the order, whose active profile keys the cache
     */
    public function availabilityFor(ShipmentDraft $draft, string $channelCode): PickupWindowsAvailability
    {
        $rules = $draft->pickupRules;
        if ($rules->reported && !$rules->needsPickup()) {
            return new PickupWindowsAvailability(null, false);
        }

        try {
            $profile = $this->profileProvider->getProfile($channelCode, $this->profileProvider->getActiveEnvironment($channelCode));
            $query = PickupWindowQuery::fromRequest($draft->request);
            $windows = $this->cache->find($profile, $query);
            if (null !== $windows) {
                return new PickupWindowsAvailability($windows, false);
            }

            $autoFetch = $this->autoFetchEnabled && $rules->reported && $draft->ordersCourier() && $draft->isQuotable() &&
                !$this->cache->recentlyFailed($profile, $query);

            return new PickupWindowsAvailability(null, $autoFetch);
        } catch (ConfigurationException) {
            // Rendering the draft must not fail on configuration: no windows and no automatic fetch.
            return new PickupWindowsAvailability(null, false);
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the cached Polkurier pickup windows for the draft page.', ['exception_class' => $error::class, 'channel' => $channelCode]);

            return new PickupWindowsAvailability(null, false);
        }
    }

    /**
     * The cached windows for the draft's current query, or null when none are cached, the service needs no
     * pickup or the channel profile cannot be resolved. Never throws.
     */
    public function forDraft(ShipmentDraft $draft, string $channelCode): ?PickupWindowsResult
    {
        $rules = $draft->pickupRules;
        if ($rules->reported && !$rules->needsPickup()) {
            return null;
        }

        try {
            $profile = $this->profileProvider->getProfile($channelCode, $this->profileProvider->getActiveEnvironment($channelCode));

            return $this->cache->find($profile, PickupWindowQuery::fromRequest($draft->request));
        } catch (ConfigurationException) {
            // Rendering the draft must not fail on configuration: no windows means "fetch them first".
            return null;
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the cached Polkurier pickup windows for a draft.', ['exception_class' => $error::class, 'channel' => $channelCode]);

            return null;
        }
    }
}
