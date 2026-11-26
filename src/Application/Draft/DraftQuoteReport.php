<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Outcome of quoting one shipment draft, as shown to the admin and never stored (ADR-0011,
 * decision 5).
 *
 * Built by QuoteShipmentDraft and turned into a flash message by the Sylius admin presenter. Holds
 * no recipient data: only the service, the price, the error category and the correlation id that
 * leads to the log entry.
 *
 * @internal
 */
final class DraftQuoteReport
{
    /**
     * @param DraftQuoteOutcome         $outcome              what the action ended with
     * @param string                    $serviceCode          service of the draft ('' when unmapped)
     * @param ApiEnvironment|null       $environment          environment of the channel's active profile; null when unresolved
     * @param string                    $correlationId        id of the log entry of this attempt
     * @param ValuationResult|null      $valuation            the API answer; set for the four valuation outcomes only
     * @param ApiErrorCategory|null     $errorCategory        set for Failed only
     * @param ConfigurationProblem|null $configurationProblem set for a Failed configuration error only
     */
    public function __construct(
        public readonly DraftQuoteOutcome $outcome,
        public readonly string $serviceCode,
        public readonly ?ApiEnvironment $environment,
        public readonly string $correlationId,
        public readonly ?ValuationResult $valuation = null,
        public readonly ?ApiErrorCategory $errorCategory = null,
        public readonly ?ConfigurationProblem $configurationProblem = null,
    ) {
        $answered = !\in_array($outcome, [DraftQuoteOutcome::NotSendable, DraftQuoteOutcome::Failed], true);
        if ($answered !== (null !== $valuation)) {
            throw new \InvalidArgumentException('Only an answered quote carries a valuation, and it always does.');
        }
        if ((DraftQuoteOutcome::Failed === $outcome) !== (null !== $errorCategory)) {
            throw new \InvalidArgumentException('Only a failed quote carries an error category, and it always does.');
        }
        if (null !== $configurationProblem && ApiErrorCategory::Configuration !== $errorCategory) {
            throw new \InvalidArgumentException('A configuration problem belongs to a configuration error only.');
        }
    }

    /** True when the answer came from the mock transport, not from Polkurier. */
    public function isSimulated(): bool
    {
        return true === $this->valuation?->simulated;
    }
}
