<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

/**
 * Outcome of CarrierCatalogSnapshots::refresh().
 *
 * `snapshot` is the list now stored for the account. When the API answered with an empty list while
 * a non-empty one was stored, the old snapshot is kept and `emptyListIgnored` is true: the SDK turns
 * some malformed responses into an empty list (docs/api-contracts.md 6.3), and silently wiping the
 * list would mark every mapping of the channel as unavailable.
 *
 * @internal
 */
final class CarrierCatalogRefresh
{
    public function __construct(
        public readonly CarrierCatalogSnapshot $snapshot,
        public readonly bool $emptyListIgnored = false,
    ) {
    }
}
