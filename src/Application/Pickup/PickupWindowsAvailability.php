<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

use Polkurier\SyliusPlugin\Application\Port\Result\PickupWindowsResult;

/**
 * What the draft page knows about the pickup windows of a draft without calling the API (ADR-0014 W7a).
 *
 * Read model built by AvailablePickupWindows::availabilityFor() from the local cache: the windows cached for the
 * draft's current query, and whether the page should ask for them by itself once it is shown (the pickup live card's
 * one-time `load` action).
 *
 * @internal
 */
final class PickupWindowsAvailability
{
    /**
     * @param PickupWindowsResult|null $windows   the cached windows for the draft's current query, null when none are cached
     * @param bool                     $autoFetch true when the page should fetch the windows once by itself
     */
    public function __construct(
        public readonly ?PickupWindowsResult $windows,
        public readonly bool $autoFetch,
    ) {
    }
}
