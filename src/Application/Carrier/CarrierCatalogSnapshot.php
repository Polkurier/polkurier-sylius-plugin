<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Application\Port\Result\CarrierListResult;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Carrier\InvalidCarrierException;

/**
 * The carrier list of one Polkurier account as last fetched by an explicit admin action (ADR-0008, decision 6).
 *
 * Kept by CarrierCatalogSnapshots in a PSR-6 pool, so the mapping panel can validate and show
 * statuses without calling the API on a GET request. It carries the time of the fetch, so callers
 * can tell a fresh list from a stale one, and round-trips through a plain array for the cache.
 *
 * @internal
 */
final class CarrierCatalogSnapshot
{
    public function __construct(
        public readonly CarrierListResult $list,
        public readonly \DateTimeImmutable $fetchedAt,
    ) {
    }

    /** The carrier with this service code in the snapshot, or null when the account did not offer it. */
    public function find(string $code): ?Carrier
    {
        return $this->list->find($code);
    }

    /**
     * Whether the snapshot is older than the given age at the given moment.
     *
     * @param int $staleAfterSeconds age from which the admin should refresh the list
     */
    public function isStaleAt(\DateTimeImmutable $now, int $staleAfterSeconds): bool
    {
        return $now->getTimestamp() - $this->fetchedAt->getTimestamp() >= $staleAfterSeconds;
    }

    /**
     * Plain array form for the cache; fromArray() reverses it.
     *
     * @return array{fetched_at: int, simulated: bool, rejected_entries: int, carriers: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'fetched_at' => $this->fetchedAt->getTimestamp(),
            'simulated' => $this->list->simulated,
            'rejected_entries' => $this->list->rejectedEntries,
            'carriers' => array_map(static fn (Carrier $carrier): array => $carrier->toArray(), $this->list->getCarriers()),
        ];
    }

    /**
     * Rebuilds a snapshot written by toArray(), e.g. read back from the cache.
     *
     * @param array<mixed> $data
     *
     * @throws InvalidCarrierException when the array is not a snapshot written by toArray()
     */
    public static function fromArray(array $data): self
    {
        $fetchedAt = $data['fetched_at'] ?? null;
        $simulated = $data['simulated'] ?? null;
        $rejected = $data['rejected_entries'] ?? null;
        $entries = $data['carriers'] ?? null;
        if (!is_int($fetchedAt) || !is_bool($simulated) || !is_int($rejected) || $rejected < 0 || !is_array($entries) || !array_is_list($entries)) {
            throw InvalidCarrierException::forField('snapshot');
        }

        $carriers = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw InvalidCarrierException::forField('snapshot');
            }
            $carriers[] = Carrier::fromArray($entry);
        }

        try {
            $list = new CarrierListResult($carriers, $simulated, $rejected);
        } catch (\InvalidArgumentException) {
            throw InvalidCarrierException::forField('snapshot');
        }

        return new self($list, (new \DateTimeImmutable())->setTimestamp($fetchedAt));
    }
}
