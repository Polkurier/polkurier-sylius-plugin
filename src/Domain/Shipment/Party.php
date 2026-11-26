<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Sender or recipient of a shipment: the `sender` / `recipient` block of `create_order`.
 *
 * Holds the values as they come from the order or the sender configuration, unvalidated, so the
 * draft can show every problem at once; ShipmentRequestValidator decides what may be sent. A
 * recipient with a pickup point carries its id in $pointId. Carries personal data: __debugInfo()
 * masks every field and the object refuses serialization, like ApiProfile does with the token.
 *
 * @internal
 */
final class Party
{
    /**
     * @param string      $person      first and last name of the contact person
     * @param StreetAddress $address   street line split into street and numbers
     * @param string      $postcode    postal code; Polish codes are expected as NN-NNN
     * @param string      $city        city
     * @param string      $countryCode ISO 3166-1 alpha-2 code, upper case
     * @param string      $email       e-mail address
     * @param string      $phone       phone number as entered; normalised by WireFormat::phoneDigits()
     * @param string      $company     company name, empty for a private person
     * @param string|null $pointId     pickup or drop-off point id, null when the party uses no point
     */
    public function __construct(
        private readonly string $person,
        private readonly StreetAddress $address,
        private readonly string $postcode,
        private readonly string $city,
        private readonly string $countryCode,
        private readonly string $email,
        private readonly string $phone,
        private readonly string $company = '',
        private readonly ?string $pointId = null,
    ) {
    }

    public function getPerson(): string
    {
        return $this->person;
    }

    public function getAddress(): StreetAddress
    {
        return $this->address;
    }

    public function getPostcode(): string
    {
        return $this->postcode;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function getCountryCode(): string
    {
        return $this->countryCode;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPhone(): string
    {
        return $this->phone;
    }

    public function getCompany(): string
    {
        return $this->company;
    }

    public function getPointId(): ?string
    {
        return $this->pointId;
    }

    /** Copy of the party with another point id, e.g. a sender whose drop-off point the service does not take (P10). */
    public function withPointId(?string $pointId): self
    {
        return new self(
            $this->person,
            $this->address,
            $this->postcode,
            $this->city,
            $this->countryCode,
            $this->email,
            $this->phone,
            $this->company,
            $pointId,
        );
    }

    public function usesPoint(): bool
    {
        return null !== $this->pointId && '' !== $this->pointId;
    }

    /**
     * @return array<string, string|null>
     */
    public function __debugInfo(): array
    {
        return [
            'person' => '***',
            'address' => '***',
            'postcode' => '***',
            'city' => '***',
            'countryCode' => $this->countryCode,
            'email' => '***',
            'phone' => '***',
            'company' => '***',
            'pointId' => $this->pointId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('Shipment parties carry personal data and must not be serialized.');
    }
}
