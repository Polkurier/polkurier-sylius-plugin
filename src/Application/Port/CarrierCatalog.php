<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Result\CarrierListResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Read-only list of the carriers one Polkurier account may ship with (`available_carriers`).
 *
 * Port from ADR-0005, implemented by the SDK adapter (transport `http`) and the mock adapter. The
 * list depends on the account, so callers pass the profile of a concrete channel and environment;
 * adapters are stateless and never cache. Callers decide when a call is allowed: the plugin calls
 * this only from an explicit admin action, never while rendering a page (ADR-0008, decision 7).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface CarrierCatalog
{
    /**
     * Fetches the account's carriers, with the pickup point data of each one.
     *
     * Entries the adapter cannot trust (malformed code, duplicate) are dropped and only counted.
     *
     * @throws PolkurierApiException categorized and sanitized, e.g. RateLimitedException or TransportException
     */
    public function listCarriers(ApiProfile $profile): CarrierListResult;
}
