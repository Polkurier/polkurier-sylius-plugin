<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * One row of a multi-service valuation: what the API said about a single service the account can use.
 *
 * Element of ValuationListResult, produced by Valuation::quoteAll(). Unlike ValuationResult the service
 * code is the API's, not the request's, and only two outcomes exist here: a priced service or one the
 * account may not use (with the API's reason). A service that cannot carry the shipment is not listed at all.
 * Prices are totals in grosze; the service name and the reason are single-line plain text, and the reason
 * may still name the recipient, so it is meant for the admin screen and never for logs.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ServiceQuote
{
    /**
     * @param string           $serviceCode       service code as the API reports it
     * @param string           $serviceName       display name, single line of plain text; may be empty
     * @param ValuationOutcome $outcome           Priced or Unavailable only
     * @param int|null         $netPriceMinor     net total in grosze, positive; required for Priced, forbidden otherwise
     * @param int|null         $grossPriceMinor   gross total in grosze, not below the net one; required for Priced, forbidden otherwise
     * @param string|null      $unavailableReason sanitized API explanation, only for Unavailable
     *
     * @throws \InvalidArgumentException when the outcome is not allowed or the prices and the reason do not match it
     */
    public function __construct(
        public readonly string $serviceCode,
        public readonly string $serviceName,
        public readonly ValuationOutcome $outcome,
        public readonly ?int $netPriceMinor = null,
        public readonly ?int $grossPriceMinor = null,
        public readonly ?string $unavailableReason = null,
    ) {
        if (ValuationOutcome::Priced !== $outcome && ValuationOutcome::Unavailable !== $outcome) {
            throw new \InvalidArgumentException('A service quote is either priced or unavailable.');
        }
        $priced = ValuationOutcome::Priced === $outcome;
        if ($priced !== (null !== $netPriceMinor) || $priced !== (null !== $grossPriceMinor)) {
            throw new \InvalidArgumentException('Only a priced service quote carries prices, and it carries both.');
        }
        if ($priced && ($netPriceMinor <= 0 || $grossPriceMinor < $netPriceMinor)) {
            throw new \InvalidArgumentException('A priced service quote needs a positive net price and a gross price not below it.');
        }
        if (null !== $unavailableReason && $priced) {
            throw new \InvalidArgumentException('Only an unavailable service carries an unavailability reason.');
        }
    }

    public function isPriced(): bool
    {
        return ValuationOutcome::Priced === $this->outcome;
    }
}
