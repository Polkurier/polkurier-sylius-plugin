<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Port\Result\RecipientPoint;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldDefinition;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;

/**
 * What the admin changed in a stored draft (ADR-0011 D3, P6). Every null field means "keep the
 * value computed from the order and the channel configuration".
 *
 * The pickup and the recipient pickup point are not part of the edit form: the pickup is chosen from
 * fetched windows by ChoosePickupWindow (P10) and the point is confirmed by OverrideRecipientPoint (P11).
 * Each action replaces only its own part through withPickup() / withRecipientPoint(), and
 * SaveShipmentDraft keeps both when the admin saves other edits.
 *
 * The service comes from the shipping method mapping unless the admin chose another one (ADR-0014 W6-D1, W6-D2): only
 * the service code is stored, its name and whether it delivers to a point are derived on read from the active account's
 * carrier list and PointServiceRegistry, and the draft checks it against that account's service capabilities (P8). The
 * recipient data come from the order, except the
 * fields of the sparse RecipientOverride (ADR-0014 W3). The label address (P11a), the additional services
 * (P13 S2) and the carrier fields (P13 S3) are part of the edit form.
 *
 * @internal
 */
final class DraftOverrides
{
    /**
     * @param int|null              $senderId         sender of the order's channel; null = channel default
     * @param ShipmentType|null     $shipmentType     null = from the parcel template, else box
     * @param list<ParcelOverride>|null $parcels     the whole parcel list the admin entered, in order (ADR-0014 W5-D2);
     *                                                 null = one parcel with the template dimensions and the computed
     *                                                 weight; never empty
     * @param string|null           $description      null = channel description template; still transliterated and fitted
     * @param RecipientOverride|null $recipient     null = recipient data from the order, street from the parser
     * @param CodOverride|null      $cod              null = cash on delivery from the payment method mapping (D6, P7)
     * @param int|null              $insuranceMinor   declared value in grosze; null = the channel default (P9), 0 = explicitly not insured
     * @param PickupOverride|null   $pickup           null = no pickup chosen and `nocourierorder` from the carrier list (P10)
     * @param RecipientPoint|null   $recipientPoint   point confirmed by the admin; null = the point the customer chose (P11)
     * @param CoverAddressOverride|null $coverAddress null = the channel's default label address, if any (P11a)
     * @param list<AdditionalService>|null $additionalServices null = the channel's default services (P13 S2); [] = explicitly none
     * @param array<string, string>  $additionalFields carrier field name => value the admin entered (P13 S3); there are no
     *                                                 defaults, [] = none entered
     * @param string|null           $serviceCode      Polkurier service chosen instead of the mapping's (ADR-0014 W6-D1); null = the
     *                                                 shipping method mapping's service; must match Carrier::CODE_PATTERN
     */
    public function __construct(
        public readonly ?int $senderId = null,
        public readonly ?ShipmentType $shipmentType = null,
        public readonly ?array $parcels = null,
        public readonly ?string $description = null,
        public readonly ?RecipientOverride $recipient = null,
        public readonly ?CodOverride $cod = null,
        public readonly ?int $insuranceMinor = null,
        public readonly ?PickupOverride $pickup = null,
        public readonly ?RecipientPoint $recipientPoint = null,
        public readonly ?CoverAddressOverride $coverAddress = null,
        public readonly ?array $additionalServices = null,
        public readonly array $additionalFields = [],
        public readonly ?string $serviceCode = null,
    ) {
        if (null !== $serviceCode && !Carrier::isValidCode($serviceCode)) {
            throw new \InvalidArgumentException('The service code must be a Polkurier service code.');
        }
        foreach ($additionalFields as $name => $value) {
            if (!is_string($name) || 1 !== preg_match(AdditionalFieldDefinition::NAME_PATTERN, $name) || !is_string($value) || '' === $value) {
                throw new \InvalidArgumentException('The additional fields must map field names to non-empty strings.');
            }
        }
        if (null !== $parcels) {
            if ([] === $parcels || !array_is_list($parcels)) {
                throw new \InvalidArgumentException('The parcels must be a non-empty list; null inherits the computed parcel.');
            }
            foreach ($parcels as $parcel) {
                if (!$parcel instanceof ParcelOverride) {
                    throw new \InvalidArgumentException('Every parcel must be a ParcelOverride.');
                }
            }
        }
        if (null !== $additionalServices) {
            if (!array_is_list($additionalServices)) {
                throw new \InvalidArgumentException('The additional services must be a list.');
            }
            foreach ($additionalServices as $service) {
                if (!$service instanceof AdditionalService) {
                    throw new \InvalidArgumentException('Every additional service must be an AdditionalService.');
                }
            }
        }
    }

    /** The same overrides with another pickup choice (P10); every other field is kept. */
    public function withPickup(?PickupOverride $pickup): self
    {
        return $this->copy(pickup: $pickup, recipientPoint: $this->recipientPoint);
    }

    /** The same overrides with another admin recipient point (P11); null restores the customer's point. */
    public function withRecipientPoint(?RecipientPoint $recipientPoint): self
    {
        return $this->copy(pickup: $this->pickup, recipientPoint: $recipientPoint);
    }

    /**
     * The sections of the draft form the admin changed (ADR-0014 D10, W2b), in the order of DraftSection.
     *
     * Feeds the "Changed" badge and the "Restore" button of each card; the pickup and the recipient
     * point are not form sections and are never listed.
     *
     * @return list<DraftSection>
     */
    public function changedSections(): array
    {
        return array_values(array_filter(DraftSection::cases(), $this->changes(...)));
    }

    /**
     * True when the given section holds an override.
     *
     * @param DraftSection $section section of the draft form
     */
    public function changes(DraftSection $section): bool
    {
        return match ($section) {
            DraftSection::Sender => null !== $this->senderId,
            DraftSection::Recipient => null !== $this->recipient,
            DraftSection::Parcel => null !== $this->parcels || null !== $this->shipmentType,
            DraftSection::Description => null !== $this->description,
            DraftSection::Service => null !== $this->serviceCode,
            DraftSection::AdditionalServices => null !== $this->additionalServices,
            DraftSection::AdditionalFields => [] !== $this->additionalFields,
            DraftSection::Cod => null !== $this->cod,
            DraftSection::Insurance => null !== $this->insuranceMinor,
            DraftSection::CoverAddress => null !== $this->coverAddress,
        };
    }

    /**
     * The same overrides with one section back on the values computed from the order and the channel
     * (ADR-0014 W2b "Restore"); every other section, the pickup and the recipient point are kept.
     *
     * @param DraftSection $section section to restore
     */
    public function without(DraftSection $section): self
    {
        return new self(
            senderId: DraftSection::Sender === $section ? null : $this->senderId,
            shipmentType: DraftSection::Parcel === $section ? null : $this->shipmentType,
            parcels: DraftSection::Parcel === $section ? null : $this->parcels,
            description: DraftSection::Description === $section ? null : $this->description,
            recipient: DraftSection::Recipient === $section ? null : $this->recipient,
            cod: DraftSection::Cod === $section ? null : $this->cod,
            insuranceMinor: DraftSection::Insurance === $section ? null : $this->insuranceMinor,
            pickup: $this->pickup,
            recipientPoint: $this->recipientPoint,
            coverAddress: DraftSection::CoverAddress === $section ? null : $this->coverAddress,
            additionalServices: DraftSection::AdditionalServices === $section ? null : $this->additionalServices,
            additionalFields: DraftSection::AdditionalFields === $section ? [] : $this->additionalFields,
            serviceCode: DraftSection::Service === $section ? null : $this->serviceCode,
        );
    }

    /** True when nothing is overridden: storing it would only pin the computed draft. */
    public function isEmpty(): bool
    {
        return null === $this->senderId &&
            null === $this->shipmentType &&
            null === $this->parcels &&
            null === $this->description &&
            null === $this->recipient &&
            null === $this->cod &&
            null === $this->insuranceMinor &&
            null === $this->pickup &&
            null === $this->recipientPoint &&
            null === $this->coverAddress &&
            null === $this->additionalServices &&
            [] === $this->additionalFields &&
            null === $this->serviceCode;
    }

    /**
     * True when both overrides hold exactly the same values (strict comparison all the way down).
     *
     * SaveShipmentDraft uses it to skip a save that would change nothing. The loose `==` of PHP is not enough: it
     * treats 0 and null as equal (an explicit "not insured" and the inherited insurance), [] and null (explicitly no
     * services and the inherited ones), false and null (pickup choice), and numeric strings such as "01" and "1".
     *
     * @param self $other overrides to compare with, typically the stored ones
     */
    public function equals(self $other): bool
    {
        return self::same($this, $other);
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if ($a instanceof \UnitEnum || $b instanceof \UnitEnum) {
            return $a === $b;
        }
        if (is_object($a) || is_object($b)) {
            return is_object($a) && is_object($b) && $a::class === $b::class && self::same((array) $a, (array) $b);
        }
        if (is_array($a) || is_array($b)) {
            if (!is_array($a) || !is_array($b) || array_keys($a) !== array_keys($b)) {
                return false;
            }
            foreach ($a as $key => $value) {
                if (!self::same($value, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    private function copy(?PickupOverride $pickup, ?RecipientPoint $recipientPoint): self
    {
        return new self(
            senderId: $this->senderId,
            shipmentType: $this->shipmentType,
            parcels: $this->parcels,
            description: $this->description,
            recipient: $this->recipient,
            cod: $this->cod,
            insuranceMinor: $this->insuranceMinor,
            pickup: $pickup,
            recipientPoint: $recipientPoint,
            coverAddress: $this->coverAddress,
            additionalServices: $this->additionalServices,
            additionalFields: $this->additionalFields,
            serviceCode: $this->serviceCode,
        );
    }
}
