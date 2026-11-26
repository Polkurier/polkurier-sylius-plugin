<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Answer of Valuation::quoteAll(): the quotes of every service the account can use for one request.
 *
 * Holds unique service codes in the API's order. An empty list means "no valuation": it covers both the
 * `EMPTY_VALUATION` error and an empty answer without an error. `rejected` counts items the adapter dropped
 * as malformed (not a quote, bad code, bad price, duplicate code), so the admin screen can say the list may
 * be incomplete. `simulated` is true when the mock transport answered.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ValuationListResult
{
    /** @var list<ServiceQuote> */
    public readonly array $quotes;

    /**
     * @param list<ServiceQuote> $quotes    quotes with unique service codes
     * @param int                $rejected  items dropped as malformed, not negative
     * @param bool               $simulated whether the mock transport produced the list
     *
     * @throws \InvalidArgumentException when the quotes are not a list of ServiceQuote with unique codes or `rejected` is negative
     */
    public function __construct(array $quotes, public readonly int $rejected = 0, public readonly bool $simulated = false)
    {
        if (!array_is_list($quotes)) {
            throw new \InvalidArgumentException('Service quotes must be a list.');
        }
        if ($rejected < 0) {
            throw new \InvalidArgumentException('The number of rejected items cannot be negative.');
        }
        $codes = [];
        foreach ($quotes as $quote) {
            if (!$quote instanceof ServiceQuote) {
                throw new \InvalidArgumentException('Service quotes must be ServiceQuote instances.');
            }
            if (isset($codes[$quote->serviceCode])) {
                throw new \InvalidArgumentException(sprintf('Duplicate service code "%s" in a valuation list.', $quote->serviceCode));
            }
            $codes[$quote->serviceCode] = true;
        }
        $this->quotes = $quotes;
    }

    public function isEmpty(): bool
    {
        return [] === $this->quotes;
    }

    /**
     * @param string $code service code to look up
     *
     * @return ServiceQuote|null the quote of the service, null when the list does not hold it
     */
    public function find(string $code): ?ServiceQuote
    {
        foreach ($this->quotes as $quote) {
            if ($quote->serviceCode === $code) {
                return $quote;
            }
        }

        return null;
    }
}
