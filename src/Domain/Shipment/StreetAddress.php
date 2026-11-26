<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Street line of a shipment address split into street, house number and flat number.
 *
 * Sylius keeps the whole line in one field while the PDF and the SDK send three keys and the service
 * stores street and number together (`docs/api-contracts.md` 6.5, conflict). Keeping three parts
 * lets the request mapper produce either wire form from one place once Q14 is answered; joined()
 * is the form the service stores and limits to 35 characters. Carries personal data: no dumps.
 *
 * @internal
 */
final class StreetAddress
{
    /**
     * @param string $street      street or locality name without the numbers
     * @param string $houseNumber building number, may contain a letter (e.g. `12A`); empty when unknown
     * @param string $flatNumber  flat or premises number; empty when there is none
     */
    public function __construct(
        private readonly string $street,
        private readonly string $houseNumber = '',
        private readonly string $flatNumber = '',
    ) {
    }

    public function getStreet(): string
    {
        return $this->street;
    }

    public function getHouseNumber(): string
    {
        return $this->houseNumber;
    }

    public function getFlatNumber(): string
    {
        return $this->flatNumber;
    }

    /**
     * True when all three parts are exactly equal; `Testowa 1` + `2` and `Testowa` + `1 2` differ although they join
     * to the same line.
     */
    public function equals(self $other): bool
    {
        return $this->street === $other->street &&
            $this->houseNumber === $other->houseNumber &&
            $this->flatNumber === $other->flatNumber;
    }

    /**
     * The line as the service stores it: `street house/flat`, skipping empty parts.
     *
     * @return string the joined line, empty when all parts are empty
     */
    public function joined(): string
    {
        $number = $this->houseNumber;
        if ('' !== $this->flatNumber) {
            $number = '' !== $number ? $number . '/' . $this->flatNumber : $this->flatNumber;
        }

        return trim($this->street . ' ' . $number);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['street' => '***', 'houseNumber' => '***', 'flatNumber' => '***'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('Shipment addresses carry personal data and must not be serialized.');
    }
}
