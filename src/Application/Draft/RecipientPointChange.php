<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;

/**
 * Result of the admin's attempt to set the recipient pickup point of a draft (ADR-0011 P11).
 *
 * Holds no personal data and no point id: the point name is a public label of a carrier point.
 *
 * @internal
 */
final class RecipientPointChange
{
    /**
     * @param RecipientPointChangeOutcome $outcome       how the attempt ended
     * @param string                      $correlationId id of the log entry of this attempt
     * @param string|null                 $pointName     display name of the stored point; set only when Saved
     * @param ApiErrorCategory|null       $errorCategory set only when Failed
     *
     * @throws \InvalidArgumentException when the fields do not match the outcome
     */
    public function __construct(
        public readonly RecipientPointChangeOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?string $pointName = null,
        public readonly ?ApiErrorCategory $errorCategory = null,
    ) {
        if ((RecipientPointChangeOutcome::Saved === $outcome) !== (null !== $pointName)) {
            throw new \InvalidArgumentException('Only a saved point carries a name, and it always does.');
        }
        if ((RecipientPointChangeOutcome::Failed === $outcome) !== (null !== $errorCategory)) {
            throw new \InvalidArgumentException('Only a failed attempt carries an error category, and it always does.');
        }
    }
}
