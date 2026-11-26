<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;

/**
 * Carriers returned by CarrierCatalog for one account.
 *
 * Codes are unique (the adapter keeps the first entry of a duplicate). `rejectedEntries` counts the
 * entries dropped as untrustworthy, so the admin can be told the list is incomplete without ever
 * echoing the rejected values. `simulated` is true when the mock transport answered.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class CarrierListResult
{
    /** @var array<string, Carrier> */
    private readonly array $carriers;

    /**
     * @param list<Carrier> $carriers        carriers in API order, unique by code
     * @param bool          $simulated       whether the mock transport produced the list
     * @param int           $rejectedEntries number of API entries dropped by the adapter
     *
     * @throws \InvalidArgumentException on a duplicate code or a negative count
     */
    public function __construct(
        array $carriers,
        public readonly bool $simulated,
        public readonly int $rejectedEntries = 0,
    ) {
        if ($rejectedEntries < 0) {
            throw new \InvalidArgumentException('The number of rejected carrier entries cannot be negative.');
        }

        $byCode = [];
        foreach ($carriers as $carrier) {
            if (isset($byCode[$carrier->getCode()])) {
                throw new \InvalidArgumentException('Carrier codes in a list must be unique.');
            }
            $byCode[$carrier->getCode()] = $carrier;
        }
        $this->carriers = $byCode;
    }

    /**
     * @return list<Carrier>
     */
    public function getCarriers(): array
    {
        return array_values($this->carriers);
    }

    /** The carrier with this service code, or null when the account does not offer it. */
    public function find(string $code): ?Carrier
    {
        return $this->carriers[$code] ?? null;
    }
}
