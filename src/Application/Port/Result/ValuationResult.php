<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Quote returned by the Valuation port for one service.
 *
 * Prices are totals in grosze (PLN minor units) after promotions and rebates, present only for
 * ValuationOutcome::Priced. `unavailableReason` is the API's explanation reduced to a single line of
 * plain text; it may still name the recipient, so it is meant for the admin screen and never for
 * logs. `simulated` is true when the mock transport answered.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ValuationResult
{
    public const CURRENCY = 'PLN';

    /**
     * @param string           $serviceCode       the priced service, as sent in the request
     * @param ValuationOutcome $outcome           what the API said about the service
     * @param int|null         $netPriceMinor     net total in grosze; required for Priced, forbidden otherwise
     * @param int|null         $grossPriceMinor   gross total in grosze; required for Priced, forbidden otherwise
     * @param string|null      $unavailableReason sanitized API explanation, only for Unavailable
     * @param bool             $simulated         whether the mock transport produced the quote
     *
     * @throws \InvalidArgumentException when prices do not match the outcome or are negative
     */
    public function __construct(
        public readonly string $serviceCode,
        public readonly ValuationOutcome $outcome,
        public readonly ?int $netPriceMinor = null,
        public readonly ?int $grossPriceMinor = null,
        public readonly ?string $unavailableReason = null,
        public readonly bool $simulated = false,
    ) {
        $priced = ValuationOutcome::Priced === $outcome;
        if ($priced !== (null !== $netPriceMinor) || $priced !== (null !== $grossPriceMinor)) {
            throw new \InvalidArgumentException('Only a priced valuation carries prices, and it carries both.');
        }
        if (($netPriceMinor ?? 0) < 0 || ($grossPriceMinor ?? 0) < 0) {
            throw new \InvalidArgumentException('Valuation prices cannot be negative.');
        }
        if (null !== $unavailableReason && ValuationOutcome::Unavailable !== $outcome) {
            throw new \InvalidArgumentException('Only an unavailable service carries an unavailability reason.');
        }
    }

    public function isPriced(): bool
    {
        return ValuationOutcome::Priced === $this->outcome;
    }
}
