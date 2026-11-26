<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Sanitized outcome of RefreshCarrierCatalog, ready for the admin panel (ADR-0008, decision 7).
 *
 * Holds only structured data (counts, flags, category, correlation id), never API texts,
 * credentials or carrier payloads, so it can be rendered or logged as is.
 *
 * @internal
 */
final class CarrierCatalogRefreshReport
{
    private function __construct(
        public readonly string $channelCode,
        public readonly ApiEnvironment $environment,
        public readonly string $correlationId,
        public readonly int $carrierCount,
        public readonly int $rejectedEntries,
        public readonly bool $simulated,
        public readonly bool $emptyListIgnored,
        public readonly ?ApiErrorCategory $errorCategory,
        public readonly ?ConfigurationProblem $configurationProblem,
        public readonly bool $storageFailed,
    ) {
    }

    /**
     * The list was fetched; the counts describe the snapshot now stored for the account, which is
     * the previous one when the API answered with an empty list (`emptyListIgnored`).
     */
    public static function success(string $channelCode, ApiEnvironment $environment, string $correlationId, CarrierCatalogRefresh $refresh): self
    {
        $list = $refresh->snapshot->list;

        return new self(
            $channelCode,
            $environment,
            $correlationId,
            count($list->getCarriers()),
            $list->rejectedEntries,
            $list->simulated,
            $refresh->emptyListIgnored,
            null,
            null,
            false,
        );
    }

    /**
     * The profile could not be read or the API call failed; the previous snapshot is untouched.
     *
     * @param ConfigurationProblem|null $configurationProblem set for configuration failures only
     */
    public static function failure(
        string $channelCode,
        ApiEnvironment $environment,
        string $correlationId,
        ApiErrorCategory $errorCategory,
        ?ConfigurationProblem $configurationProblem,
    ): self {
        return new self($channelCode, $environment, $correlationId, 0, 0, false, false, $errorCategory, $configurationProblem, false);
    }

    /** The API answered but the snapshot could not be stored; the previous snapshot is untouched. */
    public static function storageFailure(string $channelCode, ApiEnvironment $environment, string $correlationId): self
    {
        return new self($channelCode, $environment, $correlationId, 0, 0, false, false, null, null, true);
    }

    public function isSuccessful(): bool
    {
        return null === $this->errorCategory && !$this->storageFailed;
    }

    /**
     * Translation key (domain "messages") of the message shown to the merchant: the specific
     * configuration problem or error category on failure, otherwise the kind of success.
     */
    public function translationKey(): string
    {
        if ($this->storageFailed) {
            return 'polkurier_sylius.carrier_catalog.storage_failed';
        }
        if (null !== $this->errorCategory) {
            return $this->configurationProblem?->translationKey() ?? $this->errorCategory->translationKey();
        }

        return 'polkurier_sylius.carrier_catalog.' . match (true) {
            $this->emptyListIgnored => 'empty_list_ignored',
            $this->simulated => 'refreshed_simulated',
            default => 'refreshed',
        };
    }
}
