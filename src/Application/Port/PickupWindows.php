<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupWindowsResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Courier pickup days and windows of a service (`get_courier_pickup_time`, ADR-0011 P10), implemented
 * by the SDK adapter (transport `http`) and the mock adapter.
 *
 * Read-only, but expensive on the Polkurier side (a cache miss may call the carrier's API once per
 * tried day), so the plugin caches the answer locally and asks only when an admin presses the button or
 * the draft page opens without cached windows (automatic, ADR-0014 W7a; switch `pickup_windows.auto_fetch`).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface PickupWindows
{
    /**
     * Lists the pickup days (up to the API's five working days) and their windows.
     *
     * No offered day is a result with no days, not an exception.
     *
     * @param ApiProfile        $profile account and endpoint of the channel and environment in use
     * @param PickupWindowQuery $query   service, shipment type and postcodes
     *
     * @throws PolkurierApiException categorized and sanitized, e.g. BusinessRejectionException or RateLimitedException
     */
    public function list(ApiProfile $profile, PickupWindowQuery $query): PickupWindowsResult;
}
