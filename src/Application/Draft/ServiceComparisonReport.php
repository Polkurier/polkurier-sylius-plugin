<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Outcome of comparing the services of one shipment draft, as shown to the admin and never stored (ADR-0014 W6-D7).
 *
 * Built by CompareDraftServices and rendered by the Sylius admin presenter. Holds no sender or recipient data: the
 * rows (service, price, unavailability reason), the counters, the error category and the correlation id that leads to
 * the log entry. Rows are ordered: priced by gross price, then unavailable, then not quoted.
 *
 * @internal
 */
final class ServiceComparisonReport
{
    /**
     * @param ServiceComparisonOutcome  $outcome              what the comparison ended with
     * @param string                    $currentServiceCode   effective service of the draft ('' when none)
     * @param ApiEnvironment|null       $environment          environment of the channel's active profile; null when unresolved
     * @param string                    $correlationId        id of the log entry of this attempt
     * @param list<ServiceComparisonRow> $rows                Compared and NoValuation only (NoValuation: all NotQuoted)
     * @param int                       $skipped              API quotes for services that are not among the candidates
     * @param int                       $rejected             items the adapter dropped as malformed
     * @param bool                      $simulated            whether the mock transport answered
     * @param ApiErrorCategory|null     $errorCategory        set for Failed only, and always there
     * @param ConfigurationProblem|null $configurationProblem set for a Failed configuration error only
     *
     * @throws \InvalidArgumentException when the parts do not match the outcome
     */
    public function __construct(
        public readonly ServiceComparisonOutcome $outcome,
        public readonly string $currentServiceCode,
        public readonly ?ApiEnvironment $environment,
        public readonly string $correlationId,
        public readonly array $rows = [],
        public readonly int $skipped = 0,
        public readonly int $rejected = 0,
        public readonly bool $simulated = false,
        public readonly ?ApiErrorCategory $errorCategory = null,
        public readonly ?ConfigurationProblem $configurationProblem = null,
    ) {
        if (!array_is_list($rows)) {
            throw new \InvalidArgumentException('Comparison rows must be a list.');
        }
        foreach ($rows as $row) {
            if (!$row instanceof ServiceComparisonRow) {
                throw new \InvalidArgumentException('Comparison rows must be ServiceComparisonRow instances.');
            }
            if (ServiceComparisonOutcome::NoValuation === $outcome && ServiceComparisonRowState::NotQuoted !== $row->state) {
                throw new \InvalidArgumentException('Without a valuation every row is not quoted.');
            }
        }
        $withRows = ServiceComparisonOutcome::Compared === $outcome || ServiceComparisonOutcome::NoValuation === $outcome;
        if (!$withRows && [] !== $rows) {
            throw new \InvalidArgumentException('Only a compared or an empty-valuation report carries rows.');
        }
        if ($skipped < 0 || $rejected < 0) {
            throw new \InvalidArgumentException('The counters cannot be negative.');
        }
        if ((ServiceComparisonOutcome::Failed === $outcome) !== (null !== $errorCategory)) {
            throw new \InvalidArgumentException('Only a failed comparison carries an error category, and it always does.');
        }
        if (null !== $configurationProblem && ApiErrorCategory::Configuration !== $errorCategory) {
            throw new \InvalidArgumentException('A configuration problem belongs to a configuration error only.');
        }
    }

    /** True when the adapter dropped malformed items, so the list may lack services. */
    public function isIncomplete(): bool
    {
        return $this->rejected > 0;
    }
}
