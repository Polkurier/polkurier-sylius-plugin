<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * The stored draft of one Sylius shipment as read from `polkurier_shipment` (state `draft`):
 * the admin's overrides and the optimistic-lock version the next save must present.
 *
 * @internal
 */
final class StoredDraft
{
    public function __construct(
        public readonly DraftOverrides $overrides,
        public readonly int $version,
    ) {
    }
}
