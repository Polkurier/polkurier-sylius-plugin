<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Proposal of StreetAddressSplitter: the split address and whether the split can be trusted.
 *
 * An unconfident split is still a usable proposal; the draft blocks courier services until the admin
 * confirms or corrects it and only warns for point services (ADR-0011, D2).
 *
 * @internal
 */
final class StreetSplit
{
    public function __construct(
        public readonly StreetAddress $address,
        public readonly bool $confident,
    ) {
    }
}
