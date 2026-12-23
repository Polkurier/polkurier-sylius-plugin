<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Read-only lookup of one pickup point by its id (`get_courier_point`, ADR-0009, decision 3): the
 * recipient's point in the checkout and the draft, and a sender's drop-off point (ADR-0011 P10, ADR-0037).
 *
 * Port implemented by the SDK adapter (transport `http`) and the simulated mock directory. The shop
 * receives only a point id from the browser; everything stored about the point (address, country,
 * cash on delivery) comes from this lookup, never from the browser. Adapters are stateless and never
 * cache; the checkout use case decides when a lookup is allowed (an explicit customer action only,
 * never while rendering a page) and caches confirmed points.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface PickupPointDirectory
{
    /**
     * Looks up a point of one map widget provider.
     *
     * Requests the adapter refuses up front (a provider outside PointServiceRegistry::PROVIDERS, an id
     * of the wrong shape) and answers it cannot trust (another point or provider, a missing country,
     * malformed fields) come back as a rejected result without echoing any value; an unknown id is
     * "not found". Neither is an exception.
     *
     * @param ApiProfile $profile  account of the channel's active environment
     * @param string     $provider map widget provider, e.g. `INPOST_PACZKOMAT`
     * @param string     $pointId  point id as reported by the map widget
     *
     * @throws PolkurierApiException categorized and sanitized, e.g. RateLimitedException or TransportException
     */
    public function findPoint(ApiProfile $profile, string $provider, string $pointId): PickupPointLookupResult;
}
