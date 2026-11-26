<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupWindowsResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Outcome of fetching a draft's pickup windows (ADR-0011 P10), turned into a flash message by the admin
 * presenter. Holds no personal data: the service, the windows, the error category and the correlation id.
 *
 * @internal
 */
final class PickupWindowsReport
{
    /**
     * @param PickupWindowsOutcome      $outcome              what the action ended with
     * @param string                    $serviceCode          service of the draft
     * @param ApiEnvironment|null       $environment          environment of the channel's active profile; null when unresolved
     * @param string                    $correlationId        id of the log entry of this attempt
     * @param PickupWindowsResult|null  $windows              set for Fetched and Cached only
     * @param ApiErrorCategory|null     $errorCategory        set for Failed only
     * @param ConfigurationProblem|null $configurationProblem set for a Failed configuration error only
     *
     * @throws \InvalidArgumentException when the fields do not match the outcome
     */
    public function __construct(
        public readonly PickupWindowsOutcome $outcome,
        public readonly string $serviceCode,
        public readonly ?ApiEnvironment $environment,
        public readonly string $correlationId,
        public readonly ?PickupWindowsResult $windows = null,
        public readonly ?ApiErrorCategory $errorCategory = null,
        public readonly ?ConfigurationProblem $configurationProblem = null,
    ) {
        $answered = \in_array($outcome, [PickupWindowsOutcome::Fetched, PickupWindowsOutcome::Cached], true);
        if ($answered !== (null !== $windows)) {
            throw new \InvalidArgumentException('Only an answered fetch carries pickup windows, and it always does.');
        }
        if ((PickupWindowsOutcome::Failed === $outcome) !== (null !== $errorCategory)) {
            throw new \InvalidArgumentException('Only a failed fetch carries an error category, and it always does.');
        }
    }

    public function isSimulated(): bool
    {
        return true === $this->windows?->simulated;
    }
}
