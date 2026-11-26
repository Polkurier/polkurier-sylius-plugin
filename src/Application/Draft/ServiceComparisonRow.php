<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * One candidate service in the comparison of a shipment draft (ADR-0014 W6-D7), as shown to the admin and never stored.
 *
 * Built by CompareDraftServices from a DraftServiceChoice and the matching ServiceQuote. Prices are totals in
 * grosze. The unavailability reason is sanitized API text that may name the recipient: for the admin screen only,
 * never for logs.
 *
 * @internal
 */
final class ServiceComparisonRow
{
    /**
     * @param string                     $serviceCode       Polkurier service code
     * @param string                     $serviceName       display name, the code when none is known
     * @param bool                       $pointService      whether the service delivers to a recipient pickup point
     * @param ServiceComparisonRowState  $state             what the valuation said
     * @param int|null                   $netPriceMinor     net total, Priced only
     * @param int|null                   $grossPriceMinor   gross total, Priced only, not below the net one
     * @param string|null                $unavailableReason API explanation, Unavailable only
     * @param bool                       $current           whether it is the draft's effective service
     * @param bool                       $default           whether it is the shipping method mapping's service
     *
     * @throws \InvalidArgumentException when the prices and the reason do not match the state
     */
    public function __construct(
        public readonly string $serviceCode,
        public readonly string $serviceName,
        public readonly bool $pointService,
        public readonly ServiceComparisonRowState $state,
        public readonly ?int $netPriceMinor = null,
        public readonly ?int $grossPriceMinor = null,
        public readonly ?string $unavailableReason = null,
        public readonly bool $current = false,
        public readonly bool $default = false,
    ) {
        $priced = ServiceComparisonRowState::Priced === $state;
        if ($priced !== (null !== $netPriceMinor) || $priced !== (null !== $grossPriceMinor)) {
            throw new \InvalidArgumentException('Only a priced row carries prices, and it carries both.');
        }
        if ($priced && ($netPriceMinor <= 0 || $grossPriceMinor < $netPriceMinor)) {
            throw new \InvalidArgumentException('A priced row needs a positive net price and a gross price not below it.');
        }
        if (null !== $unavailableReason && ServiceComparisonRowState::Unavailable !== $state) {
            throw new \InvalidArgumentException('Only an unavailable row carries a reason.');
        }
    }

    public function isPriced(): bool
    {
        return ServiceComparisonRowState::Priced === $this->state;
    }
}
