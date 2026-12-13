<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * The rows of one channel on the bulk page with the environment and account banner of that channel (ADR-0028 K5, K13).
 *
 * Built by BulkReviewBuilder; every row of a section shares the channel's active environment and ConfirmationTarget key,
 * so the banner the admin sees is the account each row's CreateShipment call compares against.
 *
 * @internal
 */
final readonly class BulkChannelSection
{
    /**
     * @param string              $channelCode channel code
     * @param string              $channelName channel name (falls back to the code)
     * @param ApiEnvironment|null $environment active environment; null when the channel is not configured
     * @param bool                $simulated   the mock transport is active
     * @param string              $target      ConfirmationTarget::key() of the channel's account; '' when unresolved
     * @param list<BulkReviewRow> $rows        rows of the channel in selection order
     */
    public function __construct(
        public string $channelCode,
        public string $channelName,
        public ?ApiEnvironment $environment,
        public bool $simulated,
        public string $target,
        public array $rows,
    ) {
    }

    /** Rows the admin may tick. */
    public function selectableCount(): int
    {
        return \count(array_filter($this->rows, static fn (BulkReviewRow $row): bool => $row->isSelectable()));
    }
}
