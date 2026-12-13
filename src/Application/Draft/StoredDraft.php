<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * The stored draft of one Sylius shipment as read from `polkurier_shipment` (state `draft`):
 * the admin's overrides and the optimistic-lock version the next save must present.
 *
 * `refusalText` is the cleaned API text of the last create_order refusal that returned the shipment to draft
 * (ADR-0029), read from the same row; null when there is none. It is not an override and is never written by a draft save.
 *
 * @internal
 */
final class StoredDraft
{
    public function __construct(
        public readonly DraftOverrides $overrides,
        public readonly int $version,
        public readonly ?string $refusalText = null,
    ) {
    }
}
