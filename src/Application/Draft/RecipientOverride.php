<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;

/**
 * Recipient data the admin changed in a stored draft, bound to the order data it changes (ADR-0011 D2, ADR-0014 W3).
 *
 * Application layer value object held by DraftOverrides and persisted by the ShipmentDraftStore adapter. It is sparse:
 * every null field keeps the value read from the order, and only the changed fields are stored (data minimisation).
 * `$sourceFingerprint` is the fingerprint of the order data at the time of the change; PrepareShipmentDraft applies the
 * override only while the order still has that fingerprint and otherwise drops it with a warning, so an override is
 * never sent for a different recipient. The fingerprint is RecipientFingerprint::of() over every recipient field of
 * the order (W3-D1); a street-only override stored before W3 carries the legacy AddressFingerprint, which
 * RecipientFingerprint::matches() still accepts for it (W3-D2).
 *
 * Carries personal data: dumps are masked and serialization is refused, like Party and StreetAddress.
 *
 * @internal
 */
final class RecipientOverride
{
    /**
     * @param string             $sourceFingerprint fingerprint of the order data the override was made for
     * @param string|null        $person            contact person (first and last name); null = from the order
     * @param string|null        $company           company name; null = from the order, '' = explicitly no company
     * @param StreetAddress|null $street            street, house and flat number; null = parser split of the order street
     * @param string|null        $postcode          postcode; null = from the order
     * @param string|null        $city              city; null = from the order
     * @param string|null        $phone             phone as typed; null = from the order
     * @param string|null        $email             e-mail; null = from the order
     */
    public function __construct(
        public readonly string $sourceFingerprint,
        public readonly ?string $person = null,
        public readonly ?string $company = null,
        public readonly ?StreetAddress $street = null,
        public readonly ?string $postcode = null,
        public readonly ?string $city = null,
        public readonly ?string $phone = null,
        public readonly ?string $email = null,
    ) {
    }

    /** True when no recipient field is overridden: the override would change nothing. */
    public function isEmpty(): bool
    {
        return null === $this->street && $this->hasNoContactOverride();
    }

    /** True when only the street is overridden, i.e. the override is a street correction (ADR-0011 D2). */
    public function isStreetOnly(): bool
    {
        return null !== $this->street && $this->hasNoContactOverride();
    }

    /** The overridden fields without the fingerprint, e.g. to apply them with RecipientEdit::applyTo(). */
    public function fields(): RecipientEdit
    {
        return new RecipientEdit($this->person, $this->company, $this->street, $this->postcode, $this->city, $this->phone, $this->email);
    }

    /** @return array<string, string|null> which fields are overridden, without their values */
    public function __debugInfo(): array
    {
        $mask = static fn (mixed $value): ?string => null === $value ? null : '***';

        return [
            'sourceFingerprint' => $this->sourceFingerprint,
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
     * @throws \LogicException always: the override carries personal data
     */
    public function __serialize(): array
    {
        throw new \LogicException('Recipient overrides carry personal data and must not be serialized.');
    }

    private function hasNoContactOverride(): bool
    {
        return null === $this->person &&
            null === $this->company &&
            null === $this->postcode &&
            null === $this->city &&
            null === $this->phone &&
            null === $this->email;
    }
}
