<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;

/**
 * Answer of ActiveServiceCatalog: the state of the lookup and, when offered, the carrier entry with its
 * capabilities (ADR-0011 P8).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class CatalogService
{
    /**
     * @param Carrier|null $carrier set exactly when $state is Offered
     * @param bool                $stale       the snapshot is older than the configured staleness threshold
     * @param ApiEnvironment|null $environment active environment of the channel the lookup used (P11); null when the channel has none
     */
    public function __construct(
        public readonly CatalogServiceState $state,
        public readonly ?Carrier $carrier = null,
        public readonly bool $stale = false,
        public readonly ?ApiEnvironment $environment = null,
    ) {
        if ((CatalogServiceState::Offered === $state) !== (null !== $carrier)) {
            throw new \InvalidArgumentException('A carrier entry is given exactly for an offered service.');
        }
    }

    public static function noSnapshot(?ApiEnvironment $environment = null): self
    {
        return new self(CatalogServiceState::NoSnapshot, environment: $environment);
    }

    public static function notOffered(bool $stale = false, ?ApiEnvironment $environment = null): self
    {
        return new self(CatalogServiceState::NotOffered, null, $stale, $environment);
    }

    public static function offered(Carrier $carrier, bool $stale = false, ?ApiEnvironment $environment = null): self
    {
        return new self(CatalogServiceState::Offered, $carrier, $stale, $environment);
    }
}
