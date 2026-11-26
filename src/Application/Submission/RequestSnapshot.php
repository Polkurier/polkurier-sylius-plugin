<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;

/**
 * Frozen copy of a ShipmentRequest as stored with a submission attempt (R6, decision D10).
 *
 * Lives in the application layer next to the claim that persists it. `of()` yields the plain, JSON-able
 * array saved in `polkurier_shipment.request_snapshot`: recipient data stays in clear (same protection
 * class as `sylius_address`), the cash-on-delivery bank account is reduced to BankAccountMask's
 * `•••• 1234` form. `fingerprint()` hashes the same data unmasked and canonicalised (keys sorted, lists
 * kept in order), so a change of any field, the account number included, changes the hash.
 *
 * @internal
 */
final class RequestSnapshot
{
    /** Layout version of the snapshot, bumped whenever its shape changes. */
    public const VERSION = 1;

    /**
     * Plain array describing the whole request, with the bank account masked.
     *
     * @return array<string, mixed>
     */
    public static function of(ShipmentRequest $request): array
    {
        return self::data($request, true);
    }

    /**
     * SHA-256 (hex) of the canonical JSON of the unmasked snapshot, to detect that the request changed.
     *
     * @throws \JsonException when the request holds text that is not valid UTF-8
     */
    public static function fingerprint(ShipmentRequest $request): string
    {
        return hash('sha256', json_encode(
            self::canonical(self::data($request, false)),
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(ShipmentRequest $request, bool $maskBankAccount): array
    {
        $cod = $request->getCashOnDelivery();
        $pickup = $request->getPickup();
        $coverAddress = $request->getCoverAddress();

        return [
            'v' => self::VERSION,
            'service_code' => $request->getServiceCode(),
            'shipment_type' => $request->getShipmentType()->value,
            'description' => $request->getDescription(),
            'sender' => self::party($request->getSender()),
            'recipient' => self::party($request->getRecipient()),
            'parcels' => array_map(static fn ($parcel): array => [
                'length_cm' => $parcel->getLengthCm(),
                'width_cm' => $parcel->getWidthCm(),
                'height_cm' => $parcel->getHeightCm(),
                'weight_grams' => $parcel->getWeightGrams(),
                'amount' => $parcel->getAmount(),
                'type' => $parcel->getType()->value,
            ], $request->getParcels()),
            'cash_on_delivery' => null === $cod ? null : [
                'amount_minor' => $cod->getAmountMinor(),
                'currency' => $cod->getCurrency(),
                'settlement' => $cod->getSettlement()->value,
                'return' => $cod->getReturn()->value,
                'bank_account' => null === $cod->getBankAccount() ? null : ($maskBankAccount ? BankAccountMask::mask($cod->getBankAccount()) : $cod->getBankAccount()),
            ],
            'insurance_minor' => $request->getInsuranceMinor(),
            'additional_services' => $request->getAdditionalServices(),
            'pickup' => null === $pickup ? null : [
                'date' => $pickup->date,
                'time_from' => $pickup->timeFrom,
                'time_to' => $pickup->timeTo,
                'no_courier_order' => $pickup->noCourierOrder,
            ],
            'cover_address' => null === $coverAddress ? null : self::party($coverAddress),
            'additional_fields' => $request->getAdditionalFields(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function party(Party $party): array
    {
        return [
            'person' => $party->getPerson(),
            'company' => $party->getCompany(),
            'street' => $party->getAddress()->getStreet(),
            'house_number' => $party->getAddress()->getHouseNumber(),
            'flat_number' => $party->getAddress()->getFlatNumber(),
            'postcode' => $party->getPostcode(),
            'city' => $party->getCity(),
            'country_code' => $party->getCountryCode(),
            'email' => $party->getEmail(),
            'phone' => $party->getPhone(),
            'point_id' => $party->getPointId(),
        ];
    }

    /**
     * Sorts the keys of every map (lists keep their order) so equal data always encodes identically.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
