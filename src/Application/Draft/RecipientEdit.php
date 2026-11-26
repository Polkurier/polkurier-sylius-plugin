<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;

/**
 * The recipient fields of the admin's draft edit form as submitted, before SaveShipmentDraft turns the ones differing
 * from the order into a RecipientOverride (ADR-0014 D10, W3).
 *
 * Application layer value object carried by DraftEdit and hashed by DraftFormBasis. Every null field means "inherit
 * the value read from the order". SaveShipmentDraft compares each submitted field with the inherited value and binds
 * only the differing ones to the current order data; the street is compared part by part with the parser output
 * (W2b-3), and an uncertain parser split the admin confirms is kept although it is equal (W3-D10).
 *
 * Carries personal data: dumps are masked and serialization is refused, like Party and StreetAddress.
 *
 * @internal
 */
final class RecipientEdit
{
    /**
     * @param string|null        $person   contact person (first and last name); null = inherit
     * @param string|null        $company  company name; null = inherit, '' = explicitly no company
     * @param StreetAddress|null $street   street, house and flat number; null = inherit (all three parts empty)
     * @param string|null        $postcode postcode; null = inherit
     * @param string|null        $city     city; null = inherit
     * @param string|null        $phone    phone as typed; null = inherit
     * @param string|null        $email    e-mail; null = inherit
     * @param bool               $streetSplitConfirmed the admin confirms that the submitted street, equal to an
     *                                                 uncertain parser split, is correct (W3-D10); ignored otherwise
     */
    public function __construct(
        public readonly ?string $person = null,
        public readonly ?string $company = null,
        public readonly ?StreetAddress $street = null,
        public readonly ?string $postcode = null,
        public readonly ?string $city = null,
        public readonly ?string $phone = null,
        public readonly ?string $email = null,
        public readonly bool $streetSplitConfirmed = false,
    ) {
    }

    /** True when every field inherits: the edit submits no recipient value. */
    public function isEmpty(): bool
    {
        return null === $this->person &&
            null === $this->company &&
            null === $this->street &&
            null === $this->postcode &&
            null === $this->city &&
            null === $this->phone &&
            null === $this->email;
    }

    /**
     * The recipient with these fields in place of the given recipient's (ADR-0014 W3): what the draft sends when
     * this edit is applied to the recipient built from the order. Null fields keep the given values, the country and
     * the pickup point are always kept (they are not editable). A Polish postcode is normalized to `NN-NNN` when it
     * can be, like the order postcode; anything else is kept as given for the validator to judge.
     *
     * @param Party $recipient the recipient built from the order (ShipmentDraft::$orderRecipient)
     */
    public function applyTo(Party $recipient): Party
    {
        $postcode = $this->postcode;
        if (null !== $postcode && 'PL' === $recipient->getCountryCode()) {
            $postcode = WireFormat::polishPostcode($postcode) ?? $postcode;
        }

        return new Party(
            $this->person ?? $recipient->getPerson(),
            $this->street ?? $recipient->getAddress(),
            $postcode ?? $recipient->getPostcode(),
            $this->city ?? $recipient->getCity(),
            $recipient->getCountryCode(),
            $this->email ?? $recipient->getEmail(),
            $this->phone ?? $recipient->getPhone(),
            $this->company ?? $recipient->getCompany(),
            $recipient->getPointId(),
        );
    }

    /** @return array<string, string|null> which fields are submitted, without their values */
    public function __debugInfo(): array
    {
        $mask = static fn (mixed $value): ?string => null === $value ? null : '***';

        return [
            'person' => $mask($this->person),
            'company' => $mask($this->company),
            'street' => $mask($this->street),
            'postcode' => $mask($this->postcode),
            'city' => $mask($this->city),
            'phone' => $mask($this->phone),
            'email' => $mask($this->email),
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \LogicException always: the edit carries personal data
     */
    public function __serialize(): array
    {
        throw new \LogicException('Recipient edits carry personal data and must not be serialized.');
    }
}
