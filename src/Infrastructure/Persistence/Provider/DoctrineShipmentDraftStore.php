<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Polkurier\SyliusPlugin\Application\Draft\CodOverride;
use Polkurier\SyliusPlugin\Application\Draft\CoverAddressOverride;
use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Application\Draft\DraftOverrides;
use Polkurier\SyliusPlugin\Application\Draft\ParcelOverride;
use Polkurier\SyliusPlugin\Application\Draft\PickupOverride;
use Polkurier\SyliusPlugin\Application\Draft\RecipientOverride;
use Polkurier\SyliusPlugin\Application\Draft\StoredDraft;
use Polkurier\SyliusPlugin\Application\Port\Result\RecipientPoint;
use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldDefinition;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * ShipmentDraftStore over the `polkurier_shipment` table (ADR-0011 D3, D6, P6, P7).
 *
 * Infrastructure adapter of the admin's draft edits: maps the override columns to DraftOverrides and
 * back. The admin's recipient point (P11) is one JSON snapshot column, rebuilt through the PickupPoint
 * invariants on read. The admin's service choice (ADR-0014 W6-D1) is the `service_override` column, a draft column like
 * the others: it is not one of the submission columns, so it survives the return to `draft` after a failed or cancelled
 * order. Every operation is one atomic SQL statement on the DBAL connection instead of an ORM flush:
 * the optimistic lock is the `version = :expected` condition of the UPDATE/DELETE and the one-active-
 * draft rule is the unique (shipment_id, active_marker) index of the INSERT. A lost race therefore
 * surfaces as DraftConflictException without closing the EntityManager (which UnitOfWork::commit()
 * does on any failed flush), so the rest of the admin request keeps working, and no transaction is
 * needed (nothing nested inside the tests' transaction either). Only `draft` rows are touched here.
 * Exception messages carry no draft data.
 *
 * @internal
 */
final class DoctrineShipmentDraftStore implements ShipmentDraftStore
{
    private const TABLE = 'polkurier_shipment';

    /** Version of the stored recipient override document. */
    private const RECIPIENT_OVERRIDE_VERSION = 1;

    /** Largest stored recipient text, in bytes: the widest recipient field (e-mail) is 100 characters. */
    private const RECIPIENT_VALUE_MAX_BYTES = 255;

    /** Version of the stored parcel list document. */
    private const PARCELS_VERSION = 1;

    /** Most rows a stored parcel document may hold: beyond it the document is corrupt (the limit of the validator is WireLimits::PARCEL_MAX_ROWS). */
    private const PARCELS_MAX_STORED_ROWS = 99;

    private const PARCEL_LENGTH_MAX_CM = 1000;

    private const PARCEL_WEIGHT_MAX_GRAMS = 2_000_000;

    /** Width of the recipient_fingerprint column. */
    private const RECIPIENT_FINGERPRINT_MAX_BYTES = 80;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function find(int $shipmentId): ?StoredDraft
    {
        $row = $this->connection->fetchAssociative(
            'SELECT version, sender_id, shipment_type, parcels, description, recipient_override, recipient_fingerprint, cod_enabled, cod_amount_minor, cod_bank_account_id, cod_settlement, cod_return, insurance_minor,'
            . ' pickup_date, pickup_time_from, pickup_time_to, pickup_fingerprint, no_courier_order, recipient_point,'
            . ' cover_address_mode, cover_address_id, courier_services, additional_fields, service_override, refusal_text FROM ' . self::TABLE
            . ' WHERE shipment_id = :shipment AND active_marker = 1 AND state = :state',
            ['shipment' => $shipmentId, 'state' => PolkurierShipmentInterface::STATE_DRAFT],
        );

        return false === $row ? null : new StoredDraft($this->overridesOf($row), self::integer($row['version']), is_string($row['refusal_text']) ? $row['refusal_text'] : null);
    }

    public function save(int $shipmentId, DraftOverrides $overrides, ?int $expectedVersion): int
    {
        $columns = $this->columnsOf($overrides);
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        if (null === $expectedVersion) {
            try {
                $this->connection->insert(self::TABLE, $columns + [
                    'shipment_id' => $shipmentId,
                    'state' => PolkurierShipmentInterface::STATE_DRAFT,
                    'active_marker' => 1,
                    'version' => 1,
                    'created_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new DraftConflictException('The shipment draft was created by another request.');
            } catch (ForeignKeyConstraintViolationException) {
                throw new DraftConflictException('The shipment, the chosen sender, bank account or label address no longer exists.');
            }

            return 1;
        }

        try {
            $updated = $this->connection->update(
                self::TABLE,
                $columns + ['updated_at' => $now, 'version' => $expectedVersion + 1],
                ['shipment_id' => $shipmentId, 'active_marker' => 1, 'state' => PolkurierShipmentInterface::STATE_DRAFT, 'version' => $expectedVersion],
            );
        } catch (ForeignKeyConstraintViolationException) {
            throw new DraftConflictException('The chosen sender, bank account or label address no longer exists.');
        }
        if (0 === $updated) {
            throw new DraftConflictException('The shipment draft changed or was removed since it was loaded.');
        }

        return $expectedVersion + 1;
    }

    public function discard(int $shipmentId, int $expectedVersion): void
    {
        $deleted = $this->connection->delete(
            self::TABLE,
            ['shipment_id' => $shipmentId, 'active_marker' => 1, 'state' => PolkurierShipmentInterface::STATE_DRAFT, 'version' => $expectedVersion],
        );
        if (0 === $deleted) {
            throw new DraftConflictException('The shipment draft changed or was removed since it was loaded.');
        }
    }

    /**
     * The recipient override goes to its own two columns and the parcel list to the `parcels` column (ADR-0014 W3-D3, W5-D8).
     *
     * @return array<string, int|string|null>
     */
    private function columnsOf(DraftOverrides $overrides): array
    {
        $recipient = $overrides->recipient;

        return [
            'sender_id' => $overrides->senderId,
            'shipment_type' => $overrides->shipmentType?->value,
            'parcels' => null === $overrides->parcels ? null : self::encodeParcels($overrides->parcels),
            'description' => $overrides->description,
            'recipient_override' => null === $recipient ? null : self::encodeRecipient($recipient),
            'recipient_fingerprint' => $recipient?->sourceFingerprint,
            'cod_enabled' => null === $overrides->cod ? null : (int) $overrides->cod->enabled,
            'cod_amount_minor' => $overrides->cod?->amountMinor,
            'cod_bank_account_id' => $overrides->cod?->bankAccountId,
            'cod_settlement' => $overrides->cod?->settlement?->value,
            'cod_return' => $overrides->cod?->return?->value,
            'insurance_minor' => $overrides->insuranceMinor,
            'pickup_date' => $overrides->pickup?->date,
            'pickup_time_from' => $overrides->pickup?->timeFrom,
            'pickup_time_to' => $overrides->pickup?->timeTo,
            'pickup_fingerprint' => $overrides->pickup?->fingerprint,
            'no_courier_order' => null === $overrides->pickup?->noCourierOrder ? null : (int) $overrides->pickup->noCourierOrder,
            'recipient_point' => null === $overrides->recipientPoint ? null : self::encodePoint($overrides->recipientPoint),
            'cover_address_mode' => match ($overrides->coverAddress?->enabled) {
                null => null,
                true => PolkurierShipmentInterface::COVER_ADDRESS_CHOSEN,
                false => PolkurierShipmentInterface::COVER_ADDRESS_NONE,
            },
            'cover_address_id' => true === $overrides->coverAddress?->enabled ? $overrides->coverAddress->addressId : null,
            'courier_services' => null === $overrides->additionalServices ? null : self::encodeServices($overrides->additionalServices),
            'additional_fields' => [] === $overrides->additionalFields ? null : json_encode($overrides->additionalFields, \JSON_THROW_ON_ERROR),
            'service_override' => $overrides->serviceCode,
        ];
    }

    /**
     * An override whose stored value is unknown (written by a newer plugin version or outside it)
     * is treated as not set, so the draft falls back to the computed value instead of failing.
     *
     * @param array<string, mixed> $row
     */
    private function overridesOf(array $row): DraftOverrides
    {
        $parcels = self::parcelsOf($row);

        $recipient = self::recipientOf($row);

        $cod = null;
        if (null !== $row['cod_enabled']) {
            $cod = new CodOverride(
                1 === self::integer($row['cod_enabled']),
                null === $row['cod_amount_minor'] ? null : self::integer($row['cod_amount_minor']),
                null === $row['cod_bank_account_id'] ? null : self::integer($row['cod_bank_account_id']),
                is_string($row['cod_settlement']) ? CodSettlement::tryFrom($row['cod_settlement']) : null,
                is_string($row['cod_return']) ? CodReturn::tryFrom($row['cod_return']) : null,
            );
        }

        $pickup = new PickupOverride(
            null === $row['no_courier_order'] ? null : 1 === self::integer($row['no_courier_order']),
            is_string($row['pickup_date']) ? $row['pickup_date'] : null,
            is_string($row['pickup_time_from']) ? $row['pickup_time_from'] : null,
            is_string($row['pickup_time_to']) ? $row['pickup_time_to'] : null,
            is_string($row['pickup_fingerprint']) ? $row['pickup_fingerprint'] : null,
        );

        return new DraftOverrides(
            senderId: null === $row['sender_id'] ? null : self::integer($row['sender_id']),
            shipmentType: is_string($row['shipment_type']) ? ShipmentType::tryFrom($row['shipment_type']) : null,
            parcels: $parcels,
            description: is_string($row['description']) ? $row['description'] : null,
            recipient: $recipient,
            cod: $cod,
            insuranceMinor: null === $row['insurance_minor'] ? null : self::integer($row['insurance_minor']),
            pickup: $pickup->isEmpty() ? null : $pickup,
            recipientPoint: is_string($row['recipient_point']) ? self::decodePoint($row['recipient_point']) : null,
            coverAddress: match ($row['cover_address_mode']) {
                PolkurierShipmentInterface::COVER_ADDRESS_NONE => CoverAddressOverride::none(),
                // A deleted template keeps the mode with a null id, which the draft reports (P11a).
                PolkurierShipmentInterface::COVER_ADDRESS_CHOSEN => new CoverAddressOverride(true, null === $row['cover_address_id'] ? null : self::integer($row['cover_address_id'])),
                default => null,
            },
            additionalServices: null === $row['courier_services'] ? null : self::decodeServices($row['courier_services']),
            additionalFields: self::decodeFields($row['additional_fields']),
            // Tolerant read (ADR-0014 W6-D1): a value that is not a service code means "no override", never an error.
            serviceCode: is_string($row['service_override']) && Carrier::isValidCode($row['service_override']) ? $row['service_override'] : null,
        );
    }

    /**
     * @param list<ParcelOverride> $parcels
     */
    private static function encodeParcels(array $parcels): string
    {
        return json_encode([
            'v' => self::PARCELS_VERSION,
            'rows' => array_map(static fn (ParcelOverride $parcel): array => [
                'length_cm' => $parcel->lengthCm,
                'width_cm' => $parcel->widthCm,
                'height_cm' => $parcel->heightCm,
                'weight_grams' => $parcel->weightGrams,
                'amount' => $parcel->amount,
                'type' => $parcel->packType->value,
            ], $parcels),
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * Tolerant read of the parcel override (ADR-0014 W5-D8): a NULL column or one that is not a valid version 1 document
     * reads as "no override". WireLimits::PARCEL_MAX_ROWS is not applied here: the request validator reports a list over it.
     *
     * @param array<string, mixed> $row
     *
     * @return non-empty-list<ParcelOverride>|null
     */
    private static function parcelsOf(array $row): ?array
    {
        if (!is_string($row['parcels'])) {
            return null;
        }

        try {
            $document = json_decode($row['parcels'], true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($document) || self::PARCELS_VERSION !== ($document['v'] ?? null)) {
            return null;
        }
        $rows = $document['rows'] ?? null;
        if (!is_array($rows) || [] === $rows || !array_is_list($rows) || count($rows) > self::PARCELS_MAX_STORED_ROWS) {
            return null;
        }

        $parcels = [];
        foreach ($rows as $stored) {
            if (!is_array($stored)) {
                return null;
            }
            $length = $stored['length_cm'] ?? null;
            $width = $stored['width_cm'] ?? null;
            $height = $stored['height_cm'] ?? null;
            $weight = $stored['weight_grams'] ?? null;
            $amount = $stored['amount'] ?? null;
            $type = is_string($stored['type'] ?? null) ? PackType::tryFrom($stored['type']) : null;
            if (!self::isIntBetween($length, 0, self::PARCEL_LENGTH_MAX_CM) || !self::isIntBetween($width, 0, self::PARCEL_LENGTH_MAX_CM) ||
                !self::isIntBetween($height, 0, self::PARCEL_LENGTH_MAX_CM) || !self::isIntBetween($weight, 0, self::PARCEL_WEIGHT_MAX_GRAMS) ||
                !self::isIntBetween($amount, 1, WireLimits::PARCEL_MAX_AMOUNT) || null === $type) {
                return null;
            }
            $parcels[] = new ParcelOverride($length, $width, $height, $weight, $amount, $type);
        }

        return $parcels;
    }

    /** @phpstan-assert-if-true int $value */
    private static function isIntBetween(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }

    /**
     * Only the changed (non-null) fields are written, so the document holds the minimum of personal data. A company of ''
     * is kept: it means "explicitly no company".
     */
    private static function encodeRecipient(RecipientOverride $recipient): string
    {
        $document = ['v' => self::RECIPIENT_OVERRIDE_VERSION];
        foreach (['person' => $recipient->person, 'company' => $recipient->company] as $field => $value) {
            if (null !== $value) {
                $document[$field] = $value;
            }
        }
        if (null !== $recipient->street) {
            $document['street'] = [
                'street' => $recipient->street->getStreet(),
                'house' => $recipient->street->getHouseNumber(),
                'flat' => $recipient->street->getFlatNumber(),
            ];
        }
        foreach (['postcode' => $recipient->postcode, 'city' => $recipient->city, 'phone' => $recipient->phone, 'email' => $recipient->email] as $field => $value) {
            if (null !== $value) {
                $document[$field] = $value;
            }
        }

        return json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * Tolerant read of the recipient override (ADR-0014 W3-D3): a NULL column or one that is not a valid version 1
     * document with a fingerprint reads as "no override".
     *
     * @param array<string, mixed> $row
     */
    private static function recipientOf(array $row): ?RecipientOverride
    {
        $fingerprint = $row['recipient_fingerprint'];
        if (!is_string($row['recipient_override']) || !is_string($fingerprint) || '' === $fingerprint || strlen($fingerprint) > self::RECIPIENT_FINGERPRINT_MAX_BYTES) {
            return null;
        }

        try {
            $document = json_decode($row['recipient_override'], true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($document) || self::RECIPIENT_OVERRIDE_VERSION !== ($document['v'] ?? null)) {
            return null;
        }

        $text = [];
        foreach (['person', 'company', 'postcode', 'city', 'phone', 'email'] as $field) {
            if (!array_key_exists($field, $document)) {
                $text[$field] = null;

                continue;
            }
            if (!self::isRecipientText($document[$field])) {
                return null;
            }
            $text[$field] = $document[$field];
        }

        $street = null;
        if (array_key_exists('street', $document)) {
            $parts = $document['street'];
            if (!is_array($parts) || !self::isRecipientText($parts['street'] ?? null) || !self::isRecipientText($parts['house'] ?? null) || !self::isRecipientText($parts['flat'] ?? null)) {
                return null;
            }
            $street = new StreetAddress($parts['street'], $parts['house'], $parts['flat']);
        }

        $recipient = new RecipientOverride($fingerprint, $text['person'], $text['company'], $street, $text['postcode'], $text['city'], $text['phone'], $text['email']);

        return $recipient->isEmpty() ? null : $recipient;
    }

    /** @phpstan-assert-if-true string $value */
    private static function isRecipientText(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= self::RECIPIENT_VALUE_MAX_BYTES;
    }

    /**
     * @param list<AdditionalService> $services
     */
    private static function encodeServices(array $services): string
    {
        return json_encode(array_map(static fn (AdditionalService $service): string => $service->value, $services), \JSON_THROW_ON_ERROR);
    }

    /**
     * Fails safe: a stored value that is not a JSON list (written outside the plugin) means "explicitly no
     * services", never the channel defaults, so no paid service is ordered by accident. Unknown codes
     * (from a newer plugin version) and duplicates are dropped.
     *
     * @return list<AdditionalService>
     */
    private static function decodeServices(mixed $stored): array
    {
        if (!is_string($stored)) {
            return [];
        }

        try {
            $codes = json_decode($stored, true, 3, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($codes) || !array_is_list($codes)) {
            return [];
        }

        $services = [];
        foreach ($codes as $code) {
            $service = is_string($code) ? AdditionalService::tryFrom($code) : null;
            if (null !== $service && !in_array($service, $services, true)) {
                $services[] = $service;
            }
        }

        return $services;
    }

    /**
     * Tolerant read: a stored value that is not a JSON map reads as "no fields"; entries whose name does not
     * match the field name pattern, or whose value is not a non-empty string of at most
     * WireLimits::ADDITIONAL_FIELD_VALUE_MAX_BYTES bytes, are dropped (written outside the plugin or by a newer one).
     *
     * @return array<string, string>
     */
    private static function decodeFields(mixed $stored): array
    {
        if (!is_string($stored)) {
            return [];
        }

        try {
            $map = json_decode($stored, true, 3, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($map)) {
            return [];
        }

        $fields = [];
        foreach ($map as $name => $value) {
            if (is_string($name) && 1 === preg_match(AdditionalFieldDefinition::NAME_PATTERN, $name) &&
                is_string($value) && '' !== $value && strlen($value) <= WireLimits::ADDITIONAL_FIELD_VALUE_MAX_BYTES) {
                $fields[$name] = $value;
            }
        }

        return $fields;
    }

    private static function encodePoint(RecipientPoint $recipientPoint): string
    {
        $point = $recipientPoint->point;

        return json_encode([
            'provider' => $point->getProvider(),
            'id' => $point->getId(),
            'name' => $point->getName(),
            'street' => $point->getStreet(),
            'city' => $point->getCity(),
            'postcode' => $point->getPostcode(),
            'country' => $point->getCountryCode(),
            'cod' => $point->acceptsCashOnDelivery(),
            'environment' => $recipientPoint->environment?->value,
            'simulated' => $recipientPoint->simulated,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /** The stored snapshot, or null (not set) when it is not a valid point. */
    private static function decodePoint(string $json): ?RecipientPoint
    {
        try {
            $data = json_decode($json, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }
        $text = static fn (string $field): string => is_string($data[$field] ?? null) ? $data[$field] : '';

        try {
            $point = new PickupPoint(
                $text('provider'),
                $text('id'),
                $text('name'),
                $text('street'),
                $text('city'),
                $text('postcode'),
                $text('country'),
                true === ($data['cod'] ?? null),
            );
        } catch (InvalidPickupPointException) {
            return null;
        }

        return new RecipientPoint(
            $point,
            is_string($data['environment'] ?? null) ? ApiEnvironment::tryFrom($data['environment']) : null,
            true === ($data['simulated'] ?? null),
        );
    }

    /** A column the schema declares integer, as int whatever the driver returns (int or numeric string). */
    private static function integer(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('Expected an integer column value.');
        }

        return (int) $value;
    }
}
