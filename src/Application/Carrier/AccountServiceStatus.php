<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Availability of a mapped service on one account (sandbox or production) of a channel, with the
 * age of the snapshot it was derived from. Built by MappingStatuses for the admin grid.
 *
 * @internal
 */
final class AccountServiceStatus
{
    /**
     * @param \DateTimeImmutable|null $fetchedAt when the snapshot was fetched; null without a snapshot
     * @param bool                    $stale     snapshot older than `carrier_catalog.stale_after`
     * @param bool                    $simulated snapshot written by the `mock` transport, not by Polkurier
     */
    public function __construct(
        public readonly ApiEnvironment $environment,
        public readonly ServiceAvailability $availability,
        public readonly ?\DateTimeImmutable $fetchedAt = null,
        public readonly bool $stale = false,
        public readonly bool $simulated = false,
    ) {
    }
}
