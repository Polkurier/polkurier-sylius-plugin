<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\DescriptionTemplate;
use Polkurier\SyliusPlugin\Domain\Shipment\Parcel;
use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;

/**
 * The values a shipment draft inherits from the order and the channel for the sections whose form fields are
 * always editable (ADR-0014 D10, W2b-2, W2b-3 and W3): the parcel with the shipment type, the description, the
 * insurance, the additional services, the recipient and whether cash on delivery is on.
 *
 * Application layer value object. The inherited value of a section is the value the draft shows after "Restore"
 * of that section, so it is computed by PrepareShipmentDraft from the stored overrides without these sections
 * (ShipmentDraftProvider::inheritedFor() in the admin adapter). The recipient section is not among them: every draft
 * carries the recipient built from the order alone (ShipmentDraft::$orderRecipient), so a stored recipient override
 * needs no second computation (ADR-0014 W3). SaveShipmentDraft compares every submitted
 * section with it: a value equal to the inherited one is not an override and is not stored. The values are
 * always computed on the server, never taken from the submitted form. The recipient is personal data; it stays in
 * Party and StreetAddress, which mask themselves in dumps and refuse serialization.
 *
 * @internal
 */
final class InheritedDraftValues
{
    /**
     * Sections whose inherited values are read from the computed request, so a draft used by of() must not override
     * any of them. The recipient is compared too, but read from the order recipient, so it is not listed.
     */
    public const SECTIONS = [
        DraftSection::Parcel,
        DraftSection::Description,
        DraftSection::Insurance,
        DraftSection::AdditionalServices,
        DraftSection::Cod,
    ];

    /** Street split of the inherited recipient: the parser output of the order street. */
    public readonly StreetAddress $street;

    /** @var list<AdditionalService> */
    private readonly array $additionalServices;

    /**
     * @param ShipmentType            $shipmentType       shipment type of the computed request
     * @param Parcel|null             $parcel             first parcel of the computed request; null when it has none
     * @param string                  $description        wire description of the computed request (already fitted)
     * @param int                     $insuranceMinor     declared value of the computed request in grosze; 0 = not insured
     * @param list<AdditionalService> $additionalServices services of the computed request
     * @param Party                   $recipient          the recipient built from the order alone
     *                                                    (ShipmentDraft::$orderRecipient): order values with the parser
     *                                                    split of the order street, without the admin's override
     * @param bool                    $codEnabled         whether the computed request collects cash on delivery, i.e.
     *                                                    whether the payment method is mapped as COD in the channel
     * @param bool                    $streetSplitConfident whether the parser split of the order street is confident;
     *                                                    an uncertain split can be confirmed as is (W3-D10)
     * @param CodSettlement           $codSettlement      settlement term the draft inherits: the channel default
     *                                                    (ADR-0014 W4c), also when the draft has no cash on delivery
     * @param CodReturn               $codReturn          return method the draft inherits: the channel default (W4c)
     * @param string|null             $defaultServiceCode service of the shipping method mapping (ADR-0014 W6-D2); null without
     *                                                    a mapping. Not one of SECTIONS: the stored service override stays
     *                                                    in the computed draft, so the other values are inherited for the
     *                                                    effective service, and a submitted service equal to this one is
     *                                                    not an override
     */
    public function __construct(
        public readonly ShipmentType $shipmentType,
        public readonly ?Parcel $parcel,
        public readonly string $description,
        public readonly int $insuranceMinor,
        array $additionalServices,
        public readonly Party $recipient,
        public readonly bool $codEnabled,
        public readonly bool $streetSplitConfident = true,
        public readonly CodSettlement $codSettlement = CodSettlement::DEFAULT,
        public readonly CodReturn $codReturn = CodReturn::DEFAULT,
        public readonly ?string $defaultServiceCode = null,
    ) {
        $this->street = $recipient->getAddress();
        $this->additionalServices = self::wholeList($additionalServices);
    }

    /**
     * Reads the inherited values from a draft computed without overrides of SECTIONS.
     *
     * @param ShipmentDraft $computed draft computed from the order, the channel and the stored overrides of the
     *                                other sections only
     *
     * @throws \LogicException when the draft overrides one of SECTIONS: its values are not inherited, and using
     *                         them would drop the stored overrides on the next untouched save; also when the draft
     *                         has no order recipient (a draft not built by PrepareShipmentDraft)
     */
    public static function of(ShipmentDraft $computed): self
    {
        $overrides = $computed->stored?->overrides;
        foreach (self::SECTIONS as $section) {
            if (true === $overrides?->changes($section)) {
                throw new \LogicException(sprintf('The draft overrides the section "%s"; it cannot give the inherited values.', $section->value));
            }
        }

        $orderRecipient = $computed->orderRecipient
            ?? throw new \LogicException('The draft has no order recipient; it cannot give the inherited values.');
        $request = $computed->request;

        return new self(
            $request->getShipmentType(),
            $request->getParcels()[0] ?? null,
            $request->getDescription(),
            $request->getInsuranceMinor() ?? 0,
            array_values(array_filter(array_map(
                static fn (string $code): ?AdditionalService => AdditionalService::tryFrom($code),
                $request->getAdditionalServices(),
            ))),
            $orderRecipient,
            null !== $request->getCashOnDelivery(),
            $computed->orderStreetConfident,
            $computed->inheritedCodSettlement,
            $computed->inheritedCodReturn,
            $computed->defaultServiceCode,
        );
    }

    /**
     * True when the submitted service is the shipping method mapping's (ADR-0014 W6-D2): choosing it is no override.
     *
     * @param string $serviceCode submitted service code
     */
    public function sameService(string $serviceCode): bool
    {
        return $serviceCode === $this->defaultServiceCode;
    }

    /** True when the submitted shipment type is the inherited one. */
    public function sameShipmentType(ShipmentType $shipmentType): bool
    {
        return $shipmentType === $this->shipmentType;
    }

    /**
     * True when the submitted parcel list is the inherited one (ADR-0014 W5-D2): the draft inherits exactly one
     * computed parcel, so only a single row equal to it in every part (dimensions, weight, amount, pack type) is
     * not an override; two or more rows always are.
     *
     * @param list<ParcelOverride> $parcels submitted parcel rows in order
     */
    public function sameParcels(array $parcels): bool
    {
        return 1 === count($parcels) && $this->sameParcel($parcels[0]);
    }

    private function sameParcel(ParcelOverride $parcel): bool
    {
        $inherited = $this->parcel;

        return null !== $inherited &&
            $parcel->lengthCm === $inherited->getLengthCm() &&
            $parcel->widthCm === $inherited->getWidthCm() &&
            $parcel->heightCm === $inherited->getHeightCm() &&
            $parcel->weightGrams === $inherited->getWeightGrams() &&
            $parcel->amount === $inherited->getAmount() &&
            $parcel->packType === $inherited->getType();
    }

    /**
     * True when the submitted description would be sent as the inherited one: it is compared after the same
     * normalization (transliteration, whitespace, byte limit) the draft applies to a stored description.
     */
    public function sameDescription(string $description): bool
    {
        return DescriptionTemplate::fit($description) === $this->description;
    }

    /**
     * True when the submitted declared value is the inherited one.
     *
     * @param int $insuranceMinor declared value in grosze; 0 = not insured
     */
    public function sameInsurance(int $insuranceMinor): bool
    {
        return $insuranceMinor === $this->insuranceMinor;
    }

    /**
     * True when the submitted services are the inherited ones, whatever their order and duplicates.
     *
     * @param list<AdditionalService> $services
     */
    public function sameServices(array $services): bool
    {
        return self::wholeList($services) === $this->additionalServices;
    }

    /**
     * True when every part of the submitted street (street name, house number, flat number) is the inherited one.
     * The parts are compared separately because they go to the API as separate fields (ADR-0011 D2): another
     * split of the same line is a correction.
     */
    public function sameStreet(StreetAddress $street): bool
    {
        return $street->equals($this->street);
    }

    /**
     * The submitted recipient fields that differ from the inherited recipient, i.e. what a RecipientOverride stores
     * (ADR-0014 W3-D4, W3-D6). Every field is compared on its own:
     * - person, postcode, city, phone, e-mail: null or empty (after trim) inherits; otherwise compared after trim, so
     *   whitespace around an order value is not an override;
     * - company: null inherits; empty is "explicitly no company" and differs only when the order has a company;
     * - street: null inherits; otherwise the three parts are compared exactly (sameStreet(), S2); a street equal to
     *   an uncertain parser split is kept when the edit confirms the split (W3-D10);
     * - phone: equal when both give the same digits on the wire (WireFormat::phoneDigits() with the recipient country),
     *   e.g. `+48 500 600 700` and `500600700` in Poland;
     * - postcode: in Poland equal when both give the same `NN-NNN` (WireFormat::polishPostcode()), e.g. `00950`.
     * A differing value is returned trimmed, as typed otherwise (the phone is not reformatted).
     *
     * @param RecipientEdit $edit the submitted recipient fields
     *
     * @return RecipientEdit|null only the differing fields, the others null; null when no field differs
     */
    public function recipientChanges(RecipientEdit $edit): ?RecipientEdit
    {
        $inherited = $this->recipient;
        $country = $inherited->getCountryCode();
        $text = static fn (?string $value): ?string => null === $value || '' === trim($value) ? null : trim($value);

        $person = $text($edit->person);
        if (null !== $person && $person === trim($inherited->getPerson())) {
            $person = null;
        }

        $company = null === $edit->company ? null : trim($edit->company);
        if (null !== $company && $company === trim($inherited->getCompany())) {
            $company = null;
        }

        // A street equal to the parser split is no change, unless the admin confirms an uncertain split (W3-D10):
        // then it is stored as is, which marks the split as checked for this order data.
        $street = $edit->street;
        $confirmsSplit = $edit->streetSplitConfirmed && !$this->streetSplitConfident;
        if (null !== $street && $this->sameStreet($street) && !$confirmsSplit) {
            $street = null;
        }

        $postcode = $text($edit->postcode);
        if (null !== $postcode && self::samePostcode($postcode, $inherited->getPostcode(), $country)) {
            $postcode = null;
        }

        $city = $text($edit->city);
        if (null !== $city && $city === trim($inherited->getCity())) {
            $city = null;
        }

        $phone = $text($edit->phone);
        if (null !== $phone && self::samePhone($phone, $inherited->getPhone(), $country)) {
            $phone = null;
        }

        $email = $text($edit->email);
        if (null !== $email && $email === trim($inherited->getEmail())) {
            $email = null;
        }

        $changes = new RecipientEdit($person, $company, $street, $postcode, $city, $phone, $email);

        return $changes->isEmpty() ? null : $changes;
    }

    /**
     * What of the submitted cash on delivery is an override, or null when the submission is what the draft inherits
     * (ADR-0014 W4, W2b-3 K1/K2). Switched on or off like the payment method mapping and, when on, with no typed amount,
     * no chosen bank account and the channel's term and return method, it is inherited. A typed amount, a chosen account,
     * a term or a return method other than the channel default each pin "cash on delivery on" (W4-D1); one equal to the
     * channel default is dropped, because an empty value already means it (W4-D2, W4c-D2), while an explicit standard
     * term under a different channel default is kept. A bank account is dropped when the effective return method (chosen
     * or inherited) needs none (W4-D5). An amount or account submitted with cash on delivery off is ignored.
     *
     * @return CodOverride|null the normalized override to store, or null when nothing differs from the inherited state
     */
    public function codChanges(CodOverride $cod): ?CodOverride
    {
        if (!$cod->enabled) {
            return $this->codEnabled ? new CodOverride(false) : null;
        }

        $settlement = $this->codSettlement === $cod->settlement ? null : $cod->settlement;
        $return = $this->codReturn === $cod->return ? null : $cod->return;
        $bankAccountId = ($return ?? $this->codReturn)->requiresBankAccount() ? $cod->bankAccountId : null;

        if ($this->codEnabled && null === $cod->amountMinor && null === $bankAccountId && null === $settlement && null === $return) {
            return null;
        }

        return new CodOverride(true, $cod->amountMinor, $bankAccountId, $settlement, $return);
    }

    private static function samePostcode(string $submitted, string $inherited, string $country): bool
    {
        if ('PL' === $country) {
            $wire = WireFormat::polishPostcode($submitted);
            if (null !== $wire && $wire === WireFormat::polishPostcode($inherited)) {
                return true;
            }
        }

        return $submitted === trim($inherited);
    }

    private static function samePhone(string $submitted, string $inherited, string $country): bool
    {
        $wire = WireFormat::phoneDigits($submitted, $country);
        if (null !== $wire && $wire === WireFormat::phoneDigits($inherited, $country)) {
            return true;
        }

        return $submitted === trim($inherited);
    }

    /**
     * @param list<AdditionalService> $services
     *
     * @return list<AdditionalService> without duplicates, in whitelist order
     */
    private static function wholeList(array $services): array
    {
        return array_values(array_filter(
            AdditionalService::cases(),
            static fn (AdditionalService $case): bool => in_array($case, $services, true),
        ));
    }
}
