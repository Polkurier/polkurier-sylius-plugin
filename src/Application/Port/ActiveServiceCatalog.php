<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\CatalogService;

/**
 * The carrier list entry of a service on the account a channel currently ships with (ADR-0011 P8).
 *
 * The shipment draft checks its service rules (cash on delivery, insurance, shipment type, foreign
 * shipments, pickup points) against the snapshot of the channel's active environment only; the other
 * account never stands in for it. Implementations read stored snapshots and never call the API.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ActiveServiceCatalog
{
    /**
     * @param string $channelCode channel of the order
     * @param string $serviceCode service of the draft
     */
    public function find(string $channelCode, string $serviceCode): CatalogService;
}
