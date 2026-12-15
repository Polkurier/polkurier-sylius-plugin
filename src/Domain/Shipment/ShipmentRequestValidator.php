<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldDefinition;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Carrier\PickupRules;
use Polkurier\SyliusPlugin\Domain\Carrier\PointRequirement;
use Symfony\Component\Intl\Countries;

/**
 * Local validation of a shipment request before it reaches Polkurier (ADR-0011, decision 3).
 *
 * The service is not a reliable gatekeeper: it silently turns an unknown country into Poland, cuts
 * the description, drops an invalid recipient e-mail, moves a wrong pickup date and ignores cash on
 * delivery of zero (`docs/reference/polkurier-api-r5-answers.md` §2). Every such case must be caught
 * here, so the rules follow the most restrictive of PDF, SDK and service code — the table
 * "Rozbieżności" in ADR-0011 and `docs/api-contracts.md` 6.5.
 *
 * Reports all problems at once, by API field path and code, never with values. validate() checks the
 * request alone; validateForService() adds the rules that depend on the chosen service's carrier list
 * entry (ADR-0011 P8, P10, P13): foreign shipments, cash on delivery, insurance, shipment types, the sender
 * drop-off point, the courier pickup, additional service flags and carrier-specific fields. Which account's
 * entry applies, and what to do without one, is the application layer's decision (PrepareShipmentDraft).
 *
 * @internal
 */
final class ShipmentRequestValidator
{
    private const SERVICE_CODE_PATTERN = '/^[A-Z0-9_]{1,64}\z/';

    private const ADDITIONAL_SERVICE_PATTERN = '/^[A-Z][A-Z0-9_]{0,63}\z/';

    private const POINT_ID_PATTERN = '/^[A-Za-z0-9_-]{1,' . WireLimits::POINT_ID_MAX_LENGTH . '}\z/';

    /** Pickup day as `create_order.pickup.pickupdate` takes it (copy of the Application result pattern). */
    private const PICKUP_DATE_PATTERN = '/^\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])\z/';

    /** Pickup hour as `pickuptimefrom` / `pickuptimeto` take it. */
    private const PICKUP_TIME_PATTERN = '/^(?:[01]\d|2[0-3]):[0-5]\d\z/';

    /**
     * @param ShipmentRequest $request draft to check
     *
     * @return ValidationReport every problem found; sendable only without errors
     */
    public function validate(ShipmentRequest $request): ValidationReport
    {
        $problems = [];

        if ('' === $request->getServiceCode()) {
            $problems[] = new Problem('courier', Problem::REQUIRED);
        } elseif (1 !== preg_match(self::SERVICE_CODE_PATTERN, $request->getServiceCode())) {
            $problems[] = new Problem('courier', Problem::INVALID_FORMAT);
        }

        $description = $request->getDescription();
        if ('' === trim($description)) {
            $problems[] = new Problem('description', Problem::REQUIRED);
        } elseif (strlen($description) > WireLimits::DESCRIPTION_MAX_BYTES) {
            $problems[] = new Problem('description', Problem::TOO_LONG);
        }

        array_push($problems, ...$this->validateParty('sender', $request->getSender(), false));
        array_push($problems, ...$this->validateParty('recipient', $request->getRecipient(), true));
        $coverAddress = $request->getCoverAddress();
        if (null !== $coverAddress) {
            array_push($problems, ...$this->validateParty('cover_address', $coverAddress, false, true));
        }
        array_push($problems, ...$this->validateParcels($request->getParcels()));

        $cashOnDelivery = $request->getCashOnDelivery();
        if (null !== $cashOnDelivery) {
            array_push($problems, ...$this->validateCashOnDelivery($cashOnDelivery));
        }

        $insurance = $request->getInsuranceMinor();
        if (null !== $insurance && $insurance < 0) {
            $problems[] = new Problem('insurance', Problem::OUT_OF_RANGE);
        }

        array_push($problems, ...$this->validateAdditionalServices($request->getAdditionalServices()));
        array_push($problems, ...$this->validateServiceRules($request));
        array_push($problems, ...$this->validateAdditionalFields($request->getAdditionalFields()));

        $pickup = $request->getPickup();
        if (null !== $pickup && !$pickup->noCourierOrder) {
            array_push($problems, ...$this->validatePickup($pickup));
        }

        return new ValidationReport($problems);
    }

    /**
     * Checks the request against what the service's carrier list entry says it supports (ADR-0011 P8).
     *
     * The foreign shipment rule reads a field every snapshot has, so it always applies. The capability
     * rules (cash on delivery, insurance required with it, insurance, refused shipment types) apply only
     * when the account reported capabilities: an unknown capability is skipped, never guessed. A
     * required sender drop-off point is an error when the sender carries none (ADR-0011 P10). The courier
     * pickup rules (date, hours, skipping the courier order) follow the entry's `pickup` block; an entry
     * that did not report it only earns a warning. Additional service flags and `additional_fields` follow
     * the entry's options (P13): a flag the list reports unavailable or does not list is an error (the
     * recipient SMS is not checked, the API decides), a required field must be present, every field must
     * be one the service defines and a choice must be one of its options. Options the account did not
     * report make the draft unable to confirm the fields (an error that blocks `create_order`, not the
     * quote) when capabilities are known, and only warn per flag otherwise. Recipient pickup point rules
     * stay with the caller, because whether the mapping is a point service is not part of the request.
     *
     * @param ShipmentRequest $request draft to check
     * @param Carrier         $carrier the service's entry in the active account's carrier list
     *
     * @return ValidationReport problems caused by the service; empty when the service accepts the request
     */
    public function validateForService(ShipmentRequest $request, Carrier $carrier): ValidationReport
    {
        $problems = [];

        if ('PL' !== $request->getRecipient()->getCountryCode() && !$carrier->shipsAbroad()) {
            $problems[] = new Problem('recipient.country', Problem::FOREIGN_NOT_SUPPORTED);
        }

        $capabilities = $carrier->getCapabilities();
        if ($capabilities->reported) {
            $insurance = $request->getInsuranceMinor();
            if (null !== $request->getCashOnDelivery()) {
                if (false === $capabilities->cashOnDelivery) {
                    $problems[] = new Problem('COD', Problem::NOT_AVAILABLE);
                } elseif ($capabilities->codRequiresInsurance && (null === $insurance || 0 === $insurance)) {
                    $problems[] = new Problem('insurance', Problem::REQUIRED);
                }
            }
            if (null !== $insurance && $insurance > 0 && false === $capabilities->insurance) {
                $problems[] = new Problem('insurance', Problem::NOT_AVAILABLE);
            }
            if ($capabilities->refusesShipmentType($request->getShipmentType())) {
                $problems[] = new Problem('shipmenttype', Problem::NOT_AVAILABLE);
            }
        }

        if (PointRequirement::Required === $carrier->getSenderPoint() && !$request->getSender()->usesPoint()) {
            $problems[] = new Problem('sender.point_id', Problem::REQUIRED);
        }

        array_push($problems, ...$this->validatePickupRules($request->getPickup(), $carrier->getPickupRules()));
        array_push($problems, ...$this->validateOptions($request, $carrier));

        return new ValidationReport($problems);
    }

    /**
     * Shape of the requested additional service flags: a code that is not an upper-case identifier is
     * malformed, a well-formed one the plugin does not offer is unsupported. One problem of each kind at most.
     *
     * @param list<string> $services
     *
     * @return list<Problem>
     */
    private function validateAdditionalServices(array $services): array
    {
        $malformed = false;
        $unsupported = false;
        foreach ($services as $service) {
            if (1 !== preg_match(self::ADDITIONAL_SERVICE_PATTERN, $service)) {
                $malformed = true;
            } elseif (null === AdditionalService::tryFrom($service)) {
                $unsupported = true;
            }
        }

        $problems = [];
        if ($malformed) {
            $problems[] = new Problem('courierservice', Problem::INVALID_FORMAT);
        }
        if ($unsupported) {
            $problems[] = new Problem('courierservice', Problem::UNSUPPORTED);
        }

        return $problems;
    }

    /**
     * Shape of the carrier-specific field values. A name that does not fit the field name pattern is
     * reported once under `additional_fields` and its value is not looked at; paths and codes never
     * carry a name that failed the pattern or any value.
     *
     * @param array<string, string> $fields
     *
     * @return list<Problem>
     */
    private function validateAdditionalFields(array $fields): array
    {
        $problems = [];
        $malformedName = false;
        foreach ($fields as $name => $value) {
            if (1 !== preg_match(AdditionalFieldDefinition::NAME_PATTERN, $name)) {
                $malformedName = true;

                continue;
            }

            $path = 'additional_fields.' . $name;
            if ('' === trim($value)) {
                $problems[] = new Problem($path, Problem::REQUIRED);
            } elseif (1 !== preg_match('//u', $value) || 1 === preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $problems[] = new Problem($path, Problem::INVALID_FORMAT);
            } elseif (strlen($value) > WireLimits::ADDITIONAL_FIELD_VALUE_MAX_BYTES) {
                $problems[] = new Problem($path, Problem::TOO_LONG);
            }
        }
        if ($malformedName) {
            array_unshift($problems, new Problem('additional_fields', Problem::INVALID_FORMAT));
        }

        return $problems;
    }

    /**
     * Additional service flags and carrier-specific fields against the service's reported options (P13).
     *
     * @return list<Problem>
     */
    private function validateOptions(ShipmentRequest $request, Carrier $carrier): array
    {
        $options = $carrier->getOptions();
        $flags = [];
        foreach (array_unique($request->getAdditionalServices()) as $code) {
            $service = AdditionalService::tryFrom($code);
            if (null !== $service && $service->isCatalogChecked()) {
                $flags[] = $service;
            }
        }

        $problems = [];
        if (!$options->reported) {
            if ($carrier->getCapabilities()->reported) {
                return [new Problem('additional_fields', Problem::UNVERIFIED)];
            }
            foreach ($flags as $service) {
                $problems[] = new Problem('courierservice.' . $service->value, Problem::UNREPORTED, Severity::Warning);
            }

            return $problems;
        }

        foreach ($flags as $service) {
            if (false === $options->flagAvailable($service->value)) {
                $problems[] = new Problem('courierservice.' . $service->value, Problem::NOT_AVAILABLE);
            }
        }

        if (!$options->fieldsComplete) {
            $problems[] = new Problem('additional_fields', Problem::UNSUPPORTED);
        }

        $values = $request->getAdditionalFields();
        foreach ($options->getFields() as $definition) {
            if ($definition->required && !array_key_exists($definition->name, $values)) {
                $problems[] = new Problem('additional_fields.' . $definition->name, Problem::REQUIRED);
            }
        }
        foreach ($values as $name => $value) {
            if (1 !== preg_match(AdditionalFieldDefinition::NAME_PATTERN, $name)) {
                continue;
            }
            $definition = $options->field($name);
            if (null === $definition) {
                $problems[] = new Problem('additional_fields.' . $name, Problem::UNSUPPORTED);
            } elseif ('' !== trim($value) && !$definition->accepts($value)) {
                $problems[] = new Problem('additional_fields.' . $name, Problem::OUT_OF_RANGE);
            }
        }

        return $problems;
    }

    /**
     * Rules of the whitelisted services that do not depend on the carrier list: a recipient SMS needs a Polish mobile
     * number, and a flag the service would silently drop for the request's product (the recipient SMS on UPS) is not
     * available there.
     *
     * @return list<Problem>
     */
    private function validateServiceRules(ShipmentRequest $request): array
    {
        $recipient = $request->getRecipient();
        $mobile = null;
        $problems = [];
        foreach (array_unique($request->getAdditionalServices()) as $code) {
            $service = AdditionalService::tryFrom($code);
            if (null === $service) {
                continue;
            }
            if ($service->isSkippedBy($request->getServiceCode())) {
                $problems[] = new Problem('courierservice.' . $service->value, Problem::NOT_AVAILABLE);
            } elseif ($service->requiresRecipientMobile() &&
                !($mobile ??= WireFormat::isPolishMobile($recipient->getPhone(), $recipient->getCountryCode()))) {
                $problems[] = new Problem('courierservice.' . $service->value, Problem::RECIPIENT_NOT_MOBILE);
            }
        }

        return $problems;
    }

    /**
     * Checks a sender address on its own, e.g. when the admin saves a channel sender (ADR-0011 D4),
     * with the same rules validate() applies to `sender`.
     *
     * @param Party $sender sender address to check
     *
     * @return ValidationReport problems under `sender.*` paths
     */
    public function validateSender(Party $sender): ValidationReport
    {
        return new ValidationReport($this->validateParty('sender', $sender, false));
    }

    /**
     * Checks a recipient on its own, e.g. the recipient fields the admin edits in a shipment draft (ADR-0014 W3-D5),
     * with the same rules validate() applies to `recipient`: a recipient with a pickup point needs no address.
     *
     * @param Party $recipient recipient to check
     *
     * @return ValidationReport problems under `recipient.*` paths
     */
    public function validateRecipient(Party $recipient): ValidationReport
    {
        return new ValidationReport($this->validateParty('recipient', $recipient, true));
    }

    /**
     * Checks one parcel on its own, e.g. when the admin saves a parcel template (ADR-0011 D5),
     * with the same rules validate() applies to `packs[]`.
     *
     * @param Parcel $parcel parcel to check
     *
     * @return ValidationReport problems under `packs[0].*` paths
     */
    public function validateParcel(Parcel $parcel): ValidationReport
    {
        return new ValidationReport($this->validateParcels([$parcel]));
    }

    /**
     * Format rules of a courier pickup that orders a courier: a real calendar day, hours in pairs, from before to.
     *
     * @return list<Problem>
     */
    private function validatePickup(Pickup $pickup): array
    {
        $problems = [];
        $date = $pickup->date;
        if (null !== $date && !$this->isCalendarDate($date)) {
            $problems[] = new Problem('pickup.pickupdate', Problem::INVALID_FORMAT);
        }

        $from = $pickup->timeFrom;
        $to = $pickup->timeTo;
        if (null !== $from xor null !== $to) {
            $problems[] = new Problem('pickup.pickuptimefrom', Problem::REQUIRED);
        }
        $validFrom = null !== $from && 1 === preg_match(self::PICKUP_TIME_PATTERN, $from);
        $validTo = null !== $to && 1 === preg_match(self::PICKUP_TIME_PATTERN, $to);
        if (null !== $from && !$validFrom) {
            $problems[] = new Problem('pickup.pickuptimefrom', Problem::INVALID_FORMAT);
        }
        if (null !== $to && !$validTo) {
            $problems[] = new Problem('pickup.pickuptimeto', Problem::INVALID_FORMAT);
        }
        if ($validFrom && $validTo && $from >= $to) {
            $problems[] = new Problem('pickup.pickuptimeto', Problem::OUT_OF_RANGE);
        }

        return $problems;
    }

    private function isCalendarDate(string $date): bool
    {
        if (1 !== preg_match(self::PICKUP_DATE_PATTERN, $date)) {
            return false;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return checkdate($month, $day, $year);
    }

    /**
     * Pickup rules of the service's carrier list entry. Unreported rules are never guessed: the draft
     * only warns. Skipping the courier order bypasses the date and hours rules.
     *
     * @return list<Problem>
     */
    private function validatePickupRules(?Pickup $pickup, PickupRules $rules): array
    {
        if (!$rules->reported) {
            return [new Problem('pickup', Problem::UNVERIFIED, Severity::Warning)];
        }

        if (null !== $pickup && $pickup->noCourierOrder) {
            return $rules->noCourierOrderAvailable ? [] : [new Problem('pickup.nocourierorder', Problem::NOT_AVAILABLE)];
        }

        $problems = [];
        if ($rules->dateRequired && !($pickup?->hasDate() ?? false)) {
            $problems[] = new Problem('pickup.pickupdate', Problem::REQUIRED);
        }
        if ($rules->hoursRequired && !($pickup?->hasHours() ?? false)) {
            $problems[] = new Problem('pickup.pickuptimefrom', Problem::REQUIRED);
        }

        return $problems;
    }

    /**
     * A recipient with a pickup point needs only a phone (SDK `OrderValidator`, service
     * `OrderAddressesUtils`); fields it does carry are still checked.
     *
     * The label address (`cover_address`, $isCover) follows the sender rules with the PDF limits of its own
     * block: street 40 characters, postcode 6 and Poland only (it has no `country` key).
     *
     * @return list<Problem>
     */
    private function validateParty(string $prefix, Party $party, bool $isRecipient, bool $isCover = false): array
    {
        $problems = [];
        $addressOptional = $isRecipient && $party->usesPoint();
        $required = static function (string $field, string $value) use ($prefix, $addressOptional, &$problems): bool {
            if ('' !== trim($value)) {
                return true;
            }
            if (!$addressOptional) {
                $problems[] = new Problem($prefix . '.' . $field, Problem::REQUIRED);
            }

            return false;
        };

        if (mb_strlen($party->getCompany()) > WireLimits::COMPANY_MAX_LENGTH) {
            $problems[] = new Problem($prefix . '.company', Problem::TOO_LONG);
        }

        $person = $party->getPerson();
        if ($required('person', $person)) {
            if (mb_strlen($person) > WireLimits::PERSON_MAX_LENGTH) {
                $problems[] = new Problem($prefix . '.person', Problem::TOO_LONG);
            } elseif ((int) preg_match_all('/[A-Za-z0-9]/', $person) < WireLimits::PERSON_MIN_ALPHANUMERIC) {
                $problems[] = new Problem($prefix . '.person', Problem::TOO_SHORT);
            }
        }

        $address = $party->getAddress();
        $required('street', $address->getStreet());
        if ($required('housenumber', $address->getHouseNumber()) &&
            mb_strlen($address->getHouseNumber()) > WireLimits::HOUSE_NUMBER_MAX_LENGTH) {
            $problems[] = new Problem($prefix . '.housenumber', Problem::TOO_LONG);
        }
        if (mb_strlen($address->getFlatNumber()) > WireLimits::FLAT_NUMBER_MAX_LENGTH) {
            $problems[] = new Problem($prefix . '.flatnumber', Problem::TOO_LONG);
        }
        $streetLimit = $isCover ? WireLimits::COVER_STREET_MAX_LENGTH : WireLimits::JOINED_STREET_MAX_LENGTH;
        if (mb_strlen($address->joined()) > $streetLimit) {
            $problems[] = new Problem($prefix . '.street', Problem::TOO_LONG);
        }

        $country = $party->getCountryCode();
        $knownCountry = 1 === preg_match('/^[A-Z]{2}\z/', $country) && Countries::exists($country);
        if (!$knownCountry || ($isCover && 'PL' !== $country)) {
            $problems[] = new Problem($prefix . '.country', Problem::UNKNOWN_COUNTRY);
        }

        $postcode = $party->getPostcode();
        if ($required('postcode', $postcode)) {
            $postcodeLimit = $isCover ? WireLimits::COVER_POSTCODE_MAX_LENGTH : WireLimits::POSTCODE_MAX_LENGTH;
            if (mb_strlen($postcode) > $postcodeLimit) {
                $problems[] = new Problem($prefix . '.postcode', Problem::TOO_LONG);
            } elseif ('PL' === $country && 1 !== preg_match('/^\d{2}-\d{3}\z/', $postcode)) {
                $problems[] = new Problem($prefix . '.postcode', Problem::INVALID_FORMAT);
            }
        }

        $city = $party->getCity();
        if ($required('city', $city) && mb_strlen($city) > WireLimits::CITY_MAX_LENGTH) {
            $problems[] = new Problem($prefix . '.city', Problem::TOO_LONG);
        }

        // Required for both parties: the service drops an invalid recipient e-mail silently.
        $email = $party->getEmail();
        if ('' === trim($email)) {
            $problems[] = new Problem($prefix . '.email', Problem::REQUIRED);
        } elseif (mb_strlen($email) > WireLimits::EMAIL_MAX_LENGTH) {
            $problems[] = new Problem($prefix . '.email', Problem::TOO_LONG);
        } elseif (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            $problems[] = new Problem($prefix . '.email', Problem::INVALID_FORMAT);
        }

        if ('' === trim($party->getPhone())) {
            $problems[] = new Problem($prefix . '.phone', Problem::REQUIRED);
        } elseif (null === WireFormat::phoneDigits($party->getPhone(), $country)) {
            $problems[] = new Problem($prefix . '.phone', Problem::INVALID_FORMAT);
        }

        $pointId = $party->getPointId();
        if (null !== $pointId && '' !== $pointId) {
            if (1 !== preg_match(self::POINT_ID_PATTERN, $pointId)) {
                $problems[] = new Problem($prefix . '.point_id', Problem::INVALID_FORMAT);
            } elseif (strlen($pointId) > WireLimits::POINT_ID_DOCUMENTED_LENGTH) {
                $problems[] = new Problem($prefix . '.point_id', Problem::ABOVE_DOCUMENTED_LENGTH, Severity::Warning);
            }
        }

        return $problems;
    }

    /**
     * @param list<Parcel> $parcels
     *
     * @return list<Problem>
     */
    private function validateParcels(array $parcels): array
    {
        if ([] === $parcels) {
            return [new Problem('packs', Problem::REQUIRED)];
        }

        $problems = [];
        // Over the limit is a problem of its own, never a silent truncation (ADR-0014 W5-D3); the per-row checks still run.
        if (count($parcels) > WireLimits::PARCEL_MAX_ROWS) {
            $problems[] = new Problem('packs', Problem::OUT_OF_RANGE);
        }
        foreach ($parcels as $index => $parcel) {
            $prefix = sprintf('packs[%d].', $index);
            foreach (['length' => $parcel->getLengthCm(), 'width' => $parcel->getWidthCm(), 'height' => $parcel->getHeightCm(), 'weight' => $parcel->getWeightGrams()] as $field => $value) {
                if ($value <= 0) {
                    $problems[] = new Problem($prefix . $field, Problem::NOT_POSITIVE);
                }
            }
            if ($parcel->getAmount() < 1 || $parcel->getAmount() > WireLimits::PARCEL_MAX_AMOUNT) {
                $problems[] = new Problem($prefix . 'amount', Problem::OUT_OF_RANGE);
            }
        }

        return $problems;
    }

    /**
     * The service ignores a zero amount without an error, so a COD order with nothing to collect
     * is blocked here rather than sent as a shipment without COD.
     *
     * @return list<Problem>
     */
    private function validateCashOnDelivery(CashOnDelivery $cashOnDelivery): array
    {
        $problems = [];
        if ($cashOnDelivery->getAmountMinor() <= 0) {
            $problems[] = new Problem('COD.codamount', Problem::NOT_POSITIVE);
        }
        if ('PLN' !== $cashOnDelivery->getCurrency()) {
            $problems[] = new Problem('COD.codamount', Problem::UNSUPPORTED_CURRENCY);
        }

        $account = $cashOnDelivery->getBankAccount();
        if ($cashOnDelivery->getReturn()->requiresBankAccount()) {
            if (null === $account || '' === trim($account)) {
                $problems[] = new Problem('COD.codbankaccount', Problem::REQUIRED);
            } elseif (null === WireFormat::polishBankAccount($account)) {
                $problems[] = new Problem('COD.codbankaccount', Problem::INVALID_FORMAT);
            }
        }

        return $problems;
    }
}
