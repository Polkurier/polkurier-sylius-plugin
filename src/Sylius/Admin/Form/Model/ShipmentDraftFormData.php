<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form\Model;

use Polkurier\SyliusPlugin\Application\Draft\CodOverride;
use Polkurier\SyliusPlugin\Application\Draft\CoverAddressOverride;
use Polkurier\SyliusPlugin\Application\Draft\DraftEdit;
use Polkurier\SyliusPlugin\Application\Draft\InheritedDraftValues;
use Polkurier\SyliusPlugin\Application\Draft\ParcelOverride;
use Polkurier\SyliusPlugin\Application\Draft\RecipientEdit;
use Polkurier\SyliusPlugin\Application\Draft\RecipientEditRules;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ParcelTemplateType;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Mutable form model of ShipmentDraftType (ADR-0011, P6): the values the admin may change on a
 * shipment draft, in the units and shapes the form fields use.
 *
 * Sits between the Symfony form and the application layer: fromDraft() prefills the form with the values the
 * draft sends now, toDraftEdit() converts the submitted values into the DraftEdit consumed by SaveShipmentDraft.
 * The weight is kept in grams; the form shows kilograms. Money is kept in minor units; the form shows PLN.
 *
 * The shipment type, the parcel list (ADR-0014 W5: a list of ParcelRowData rows), the description, the insurance and the additional services have no switch
 * (ADR-0014 D10, W2b-2): they are always submitted, and SaveShipmentDraft stores only the ones that differ from
 * the values the draft inherits. An empty description inherits the channel template; an empty or zero insurance
 * means explicitly not insured; no ticked service means explicitly none. A form built by forSubmission() knows the
 * inherited values, so the parcel is validated only when the admin changed it (an untouched parcel of a channel
 * without a template, e.g. 0 × 0 × 0, can still be saved). The recipient fields and the cash on delivery are
 * always submitted too (W2b-3, ADR-0014 W3): the recipient fields show the recipient the draft sends (person,
 * company, street split, postcode, city, phone, e-mail); an empty field means "inherit" (the street: all three parts
 * empty), except the company, where empty means "explicitly no company" (W3-D4). A recipient field equal to the order
 * value is not validated and not stored, so an inherited bad value (e.g. an over-limit parser result) does not fail
 * an untouched form. The cash on delivery is a switch plus an optional amount and payout
 * account, and (W4) a settlement term and a return method that are always submitted, prefilled with the effective
 * values (W4c: when nothing is stored, the channel default of the draft, which is the standard term / bank transfer
 * for a channel without its own setting); SaveShipmentDraft drops the cash on
 * delivery when it equals the inherited one and a settlement or return equal to the channel default. The label address (P11a) is one choice:
 * inherit the channel default, none, or a template id. The carrier fields (P13 S3) are a map name => value; an
 * empty value means "not chosen" and is not stored. The service (ADR-0014 W6) is the chosen service code, prefilled with
 * the effective one; an empty choice keeps the mapping's. The basis (G1) is the DraftFormBasis token of the prefilled values,
 * which the save compares with the basis of the draft at submit time.
 *
 * @internal
 */
final class ShipmentDraftFormData
{
    /** Label address choice: use the channel default template, if any. */
    public const COVER_ADDRESS_INHERIT = 'inherit';

    /** Label address choice: no label address, even when the channel has a default. */
    public const COVER_ADDRESS_NONE = 'none';

    public ?int $senderId = null;

    /**
     * Polkurier service code (ADR-0014 W6); prefilled with the service the draft sends now (the admin's choice, else the
     * mapping's), null when there is none. Choosing the mapping's service stores no override (W6-D2).
     */
    public ?string $serviceCode = null;

    public ?string $shipmentType = null;

    /**
     * Parcel rows (ADR-0014 W5); prefilled with every parcel the draft sends now, one blank row for a new model.
     *
     * @var list<ParcelRowData>
     */
    public array $parcels;

    public ?string $description = null;

    /** Recipient contact person (first and last name); empty = the order value. */
    public ?string $person = null;

    /** Recipient company; null = the order value, '' = explicitly no company (the form submits '' for a cleared field). */
    public ?string $company = null;

    public ?string $street = null;

    public ?string $houseNumber = null;

    public ?string $flatNumber = null;

    public ?string $postcode = null;

    public ?string $city = null;

    /** Recipient phone as typed; empty = the order value. */
    public ?string $phone = null;

    public ?string $email = null;

    /**
     * The admin confirms that an uncertain street split of the order is correct (ADR-0014 W3-D10); ticked when the
     * draft sends the uncertain split as a confirmed override. Ignored for a confident split.
     */
    public bool $streetSplitConfirmed = false;

    /** Cash on delivery switch; ticked when the draft collects cash on delivery. */
    public bool $codEnabled = true;

    /** Typed COD amount in grosze (PLN); null = order total. */
    public ?int $codAmountMinor = null;

    /** Payout account id of the channel; null = channel default. */
    public ?int $codBankAccountId = null;

    /** Settlement term of the COD payout (W4); prefilled with the effective value; without a stored choice it is the channel default (W4c). */
    public ?CodSettlement $codSettlement = null;

    /** Return method of the COD payout (W4); prefilled with the effective value; without a stored choice it is the channel default (W4c). */
    public ?CodReturn $codReturn = null;

    /** Declared value in grosze (PLN); null or 0 = not insured. */
    public ?int $insuranceMinor = null;

    /** Label address choice (P11a): COVER_ADDRESS_INHERIT, COVER_ADDRESS_NONE or a template id of the order's channel. */
    public ?string $coverAddress = self::COVER_ADDRESS_INHERIT;

    /**
     * Services ticked in the form (P13 S2); shows what the draft orders now. Nothing ticked means explicitly none.
     *
     * @var list<AdditionalService>
     */
    public array $additionalServices = [];

    /**
     * Carrier-specific fields (P13 S3), field name => chosen value or null; shows what the draft sends now.
     *
     * @var array<string, ?string>
     */
    public array $additionalFields = [];

    /** Version of the stored draft the form was built from (optimistic lock); null when nothing is stored. */
    public ?int $version = null;

    /** DraftFormBasis token of the values the form was prefilled with (G1); null when the form did not carry one. */
    public ?string $basis = null;

    /** Values the draft inherits, known to a form being submitted; null skips the comparison in validate(). */
    private ?InheritedDraftValues $inherited = null;

    public function __construct()
    {
        $this->parcels = [new ParcelRowData()];
    }

    /**
     * Empty model of a submitted form that knows the inherited values of the draft, so that validate() checks the
     * parcel only when the admin changed it.
     *
     * @param InheritedDraftValues $inherited values computed on the server (ShipmentDraftProvider::inheritedFor())
     */
    public static function forSubmission(InheritedDraftValues $inherited): self
    {
        $data = new self();
        $data->inherited = $inherited;

        return $data;
    }

    /**
     * Prefills the form with what the draft sends now (the computed request with the stored overrides applied);
     * the description is the stored text as typed, so its Polish letters are kept.
     *
     * @param ShipmentDraft $draft draft of the shipment, with its stored overrides when present
     */
    public static function fromDraft(ShipmentDraft $draft): self
    {
        $data = new self();
        $overrides = $draft->stored?->overrides;

        // Every parcel the request sends: the stored list when there is one, otherwise the one computed parcel.
        $rows = array_map(ParcelRowData::fromParcel(...), $draft->request->getParcels());
        if ([] !== $rows) {
            $data->parcels = array_values($rows);
        }

        $serviceCode = $draft->request->getServiceCode();
        $data->serviceCode = '' === $serviceCode ? null : $serviceCode;
        $data->shipmentType = $draft->request->getShipmentType()->value;
        $data->description = $overrides?->description ?? $draft->request->getDescription();
        $data->insuranceMinor = $draft->request->getInsuranceMinor();

        // Always the computed request: a fresh recipient override is applied there, a stale one is ignored.
        $recipient = $draft->request->getRecipient();
        $address = $recipient->getAddress();
        $data->person = $recipient->getPerson();
        $data->company = $recipient->getCompany();
        $data->street = $address->getStreet();
        $data->houseNumber = $address->getHouseNumber();
        $data->flatNumber = $address->getFlatNumber();
        $data->postcode = $recipient->getPostcode();
        $data->city = $recipient->getCity();
        $data->phone = $recipient->getPhone();
        $data->email = $recipient->getEmail();
        // An uncertain order split the draft still sends as confident is one the admin confirmed (W3-D10).
        $data->streetSplitConfirmed = !$draft->orderStreetConfident && $draft->streetConfident &&
            true === $draft->orderRecipient?->getAddress()->equals($address);

        // The checkbox shows what the draft does now (mapping or manual); the amount and the account come only
        // from the stored override and stay empty unless typed, so saving does not freeze the order total.
        $cod = $draft->request->getCashOnDelivery();
        $data->codEnabled = null !== $cod;
        $data->codSettlement = $cod?->getSettlement() ?? $draft->inheritedCodSettlement;
        $data->codReturn = $cod?->getReturn() ?? $draft->inheritedCodReturn;

        // Ticks what the draft orders now (channel defaults or the stored choice).
        $data->additionalServices = array_values(array_filter(array_map(
            static fn (string $code): ?AdditionalService => AdditionalService::tryFrom($code),
            $draft->request->getAdditionalServices(),
        )));

        $data->additionalFields = $draft->request->getAdditionalFields();

        if (null === $overrides) {
            return $data;
        }

        $data->version = $draft->stored?->version;
        $data->senderId = $overrides->senderId;
        $data->coverAddress = self::coverAddressChoice($overrides->coverAddress);
        if (null !== $overrides->cod) {
            $data->codEnabled = $overrides->cod->enabled;
            $data->codAmountMinor = $overrides->cod->amountMinor;
            $data->codBankAccountId = $overrides->cod->bankAccountId;
            $data->codSettlement = $overrides->cod->settlement ?? $draft->inheritedCodSettlement;
            $data->codReturn = $overrides->cod->return ?? $draft->inheritedCodReturn;
        }

        return $data;
    }

    /**
     * Converts the submitted values into the edit the use case saves. The parcel, the insurance and the services are
     * always given, and so is the cash on delivery (the use case drops the ones equal to the inherited values); an
     * empty sender, shipment type or description, and a street with all three parts empty, become null, which means
     * "use the value computed from the order".
     */
    public function toDraftEdit(): DraftEdit
    {
        $description = null !== $this->description ? trim($this->description) : '';

        return new DraftEdit(
            $this->senderId,
            null !== $this->shipmentType ? ShipmentType::tryFrom($this->shipmentType) : null,
            $this->submittedParcels(),
            '' === $description ? null : $description,
            $this->submittedRecipient(),
            new CodOverride(
                $this->codEnabled,
                $this->codEnabled ? $this->codAmountMinor : null,
                $this->codEnabled ? $this->codBankAccountId : null,
                $this->codEnabled ? $this->codSettlement : null,
                $this->codEnabled ? $this->codReturn : null,
            ),
            $this->insuranceMinor ?? 0,
            $this->coverAddressOverride(),
            $this->chosenServices(),
            $this->chosenFields(),
            null === $this->serviceCode || '' === $this->serviceCode ? null : $this->serviceCode,
        );
    }

    /**
     * The submitted recipient fields, trimmed; an empty field is null (inherit), except the company, whose empty value
     * is kept as "explicitly no company" (ADR-0014 W3-D4). Null when no field is submitted.
     */
    private function submittedRecipient(): ?RecipientEdit
    {
        $text = static fn (?string $value): ?string => null === $value || '' === trim($value) ? null : trim($value);
        $edit = new RecipientEdit(
            $text($this->person),
            null === $this->company ? null : trim($this->company),
            $this->submittedStreet(),
            $text($this->postcode),
            $text($this->city),
            $text($this->phone),
            $text($this->email),
            $this->streetSplitConfirmed,
        );

        return $edit->isEmpty() ? null : $edit;
    }

    /** The submitted street split; null when street, house and flat number are all empty (inherit). */
    private function submittedStreet(): ?StreetAddress
    {
        $street = trim((string) $this->street);
        $house = trim((string) $this->houseNumber);
        $flat = trim((string) $this->flatNumber);

        return '' === $street && '' === $house && '' === $flat ? null : new StreetAddress($street, $house, $flat);
    }

    /**
     * The rows that count, by their index in the form (W5-D5): the rows that are not blank; when every row is blank,
     * the first one, which is then validated and stored as today. Empty only for an empty list.
     *
     * @return array<int, ParcelRowData>
     */
    private function countedRows(): array
    {
        $rows = array_filter($this->parcels, static fn (ParcelRowData $row): bool => !$row->isBlank());
        $first = array_key_first($this->parcels);
        if ([] === $rows && null !== $first) {
            return [$first => $this->parcels[$first]];
        }

        return $rows;
    }

    /**
     * The submitted parcel list as the use case stores it; blank rows skipped (countedRows()). An empty list is given
     * as is, and the use case refuses it.
     *
     * @return list<ParcelOverride>
     */
    private function submittedParcels(): array
    {
        return array_values(array_map(static fn (ParcelRowData $row): ParcelOverride => $row->toOverride(), $this->countedRows()));
    }

    /**
     * Form value of a stored label address choice. A chosen template that was deleted shows as "none":
     * the draft reports the missing template, and saving the form unchanged then orders no paid label
     * address instead of silently falling back to the channel default.
     */
    private static function coverAddressChoice(?CoverAddressOverride $override): string
    {
        return match (true) {
            null === $override => self::COVER_ADDRESS_INHERIT,
            !$override->enabled, null === $override->addressId => self::COVER_ADDRESS_NONE,
            default => (string) $override->addressId,
        };
    }

    /**
     * The ticked services without duplicates, in whitelist order (the order the request sends them).
     *
     * @return list<AdditionalService>
     */
    private function chosenServices(): array
    {
        $chosen = [];
        foreach ($this->additionalServices as $service) {
            if ($service instanceof AdditionalService) {
                $chosen[$service->value] = true;
            }
        }

        return array_values(array_filter(AdditionalService::cases(), static fn (AdditionalService $service): bool => isset($chosen[$service->value])));
    }

    /**
     * The carrier fields that have a value; an empty or blank choice is "not chosen".
     *
     * @return array<string, string>
     */
    private function chosenFields(): array
    {
        $chosen = [];
        foreach ($this->additionalFields as $name => $value) {
            if (is_string($value) && '' !== trim($value)) {
                $chosen[(string) $name] = trim($value);
            }
        }

        return $chosen;
    }

    /** The label address edit: null inherits the channel default. */
    private function coverAddressOverride(): ?CoverAddressOverride
    {
        $choice = $this->coverAddress;

        return match (true) {
            self::COVER_ADDRESS_NONE === $choice => CoverAddressOverride::none(),
            null !== $choice && '' !== $choice && ctype_digit($choice) => CoverAddressOverride::chosen((int) $choice),
            default => null,
        };
    }

    /**
     * Class-level validation: more than WireLimits::PARCEL_MAX_ROWS parcel rows, or none, is an error at "parcels" (W5-D3);
     * otherwise every counted row (blank rows skipped, W5-D5) is checked at "parcels[<i>].<field>", but only when the list
     * differs from the inherited parcel (always, when the inherited values are unknown); a typed COD amount must be positive and the insurance not negative. The recipient
     * fields are checked only when the inherited values are known, and only the ones that differ from the order
     * recipient (RecipientEditRules, ADR-0014 W3-D5): a changed value too long, too short or in an invalid format, or
     * a changed street without a street name, is an error at its field; a bad value the order itself carries never
     * blocks, and a missing required value stays a draft problem.
     * Registered as a Callback constraint of the form.
     */
    public static function validate(self $data, ExecutionContextInterface $context): void
    {
        self::validateParcels($data, $context);

        if ($data->codEnabled && null !== $data->codAmountMinor && $data->codAmountMinor < 1) {
            $context->buildViolation('polkurier_sylius.shipment_draft_form.not_positive')->atPath('codAmountMinor')->addViolation();
        }
        if (null !== $data->insuranceMinor && $data->insuranceMinor < 0) {
            $context->buildViolation('polkurier_sylius.shipment_draft_form.negative')->atPath('insuranceMinor')->addViolation();
        }

        $recipient = $data->submittedRecipient();
        $changes = null !== $recipient ? $data->inherited?->recipientChanges($recipient) : null;
        if (null === $data->inherited || null === $changes) {
            return;
        }
        foreach ((new RecipientEditRules())->violations($data->inherited->recipient, $changes) as $violation) {
            $context->buildViolation('polkurier_sylius.shipment_draft_form.' . $violation['code'])->atPath($violation['field'])->addViolation();
        }
    }

    /** The parcel part of validate(). */
    private static function validateParcels(self $data, ExecutionContextInterface $context): void
    {
        if (count($data->parcels) > WireLimits::PARCEL_MAX_ROWS) {
            $context->buildViolation('polkurier_sylius.shipment_draft_form.parcels_too_many')
                ->setParameter('%max%', (string) WireLimits::PARCEL_MAX_ROWS)
                ->atPath('parcels')
                ->addViolation();

            return;
        }
        if ([] === $data->parcels) {
            $context->buildViolation('polkurier_sylius.shipment_draft_form.required')->atPath('parcels')->addViolation();

            return;
        }
        if (null !== $data->inherited && $data->inherited->sameParcels($data->submittedParcels())) {
            return;
        }

        foreach ($data->countedRows() as $index => $row) {
            $path = 'parcels[' . $index . '].';
            foreach (['lengthCm', 'widthCm', 'heightCm'] as $field) {
                $value = $row->{$field};
                if (null === $value || $value < 1) {
                    $context->buildViolation('polkurier_sylius.shipment_draft_form.not_positive')->atPath($path . $field)->addViolation();
                } elseif ($value > ParcelTemplateType::MAX_DIMENSION_CM) {
                    $context->buildViolation('polkurier_sylius.shipment_draft_form.dimension_too_large')->atPath($path . $field)->addViolation();
                }
            }
            if (null === $row->weightGrams || $row->weightGrams < 1) {
                $context->buildViolation('polkurier_sylius.shipment_draft_form.not_positive')->atPath($path . 'weightGrams')->addViolation();
            } elseif ($row->weightGrams > ParcelTemplateType::MAX_WEIGHT_GRAMS) {
                $context->buildViolation('polkurier_sylius.shipment_draft_form.weight_too_large')->atPath($path . 'weightGrams')->addViolation();
            }
            if (null === PackType::tryFrom((string) $row->packType)) {
                $context->buildViolation('polkurier_sylius.shipment_draft_form.required')->atPath($path . 'packType')->addViolation();
            }
        }
    }
}
