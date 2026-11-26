<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;

/**
 * What one account's carrier list says a service supports (ADR-0011 P8, D10): cash on delivery,
 * insurance required with it, insurance, the label address service (P11a) and the shipment types it refuses.
 *
 * Read from `available_carriers` `additional_data` and stored in the catalog snapshot next to the
 * carrier. Only booleans are kept, never the API's description texts. "Unknown" is a first-class
 * state: a snapshot fetched before P8, a service listed without `additional_data` or a garbled value
 * all give null/empty values, and the shipment draft then skips the rule instead of guessing.
 * fromArray() never throws, so a damaged or future entry cannot make a whole snapshot unreadable.
 *
 * @internal
 */
final class ServiceCapabilities
{
    /** @var list<ShipmentType> */
    private readonly array $unavailableShipmentTypes;

    /**
     * @param bool               $reported                 whether the account reported capabilities at all (`additional_data` present)
     * @param bool|null          $cashOnDelivery           `COD.available`; null when not reported
     * @param bool               $codRequiresInsurance     `COD.require_insurance`, true only when reported true with COD available
     *                                                     (the SDK reads a missing flag as false, so false means "not known to be required")
     * @param bool|null          $insurance                `insurance.available`; null when not reported
     * @param list<ShipmentType> $unavailableShipmentTypes types the account explicitly reports as unavailable
     * @param bool|null          $coverAddress             `COVER_ADDRESS_SENDER` availability (P11a); null when not reported,
     *                                                     including every snapshot stored before P11a
     */
    public function __construct(
        public readonly bool $reported = false,
        public readonly ?bool $cashOnDelivery = null,
        public readonly bool $codRequiresInsurance = false,
        public readonly ?bool $insurance = null,
        array $unavailableShipmentTypes = [],
        public readonly ?bool $coverAddress = null,
    ) {
        $types = [];
        foreach ($unavailableShipmentTypes as $type) {
            if ($type instanceof ShipmentType && !in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
        $this->unavailableShipmentTypes = $types;
    }

    /** Nothing reported: every capability rule is skipped. */
    public static function unknown(): self
    {
        return new self();
    }

    /**
     * Rebuilds capabilities from toArray() output; anything unreadable becomes "unknown" instead of an error.
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || true !== ($data['reported'] ?? null)) {
            return self::unknown();
        }

        $types = [];
        $rawTypes = $data['unavailable_shipment_types'] ?? [];
        foreach (is_array($rawTypes) ? $rawTypes : [] as $value) {
            $type = is_string($value) ? ShipmentType::tryFrom($value) : null;
            if (null !== $type) {
                $types[] = $type;
            }
        }

        $cod = $data['cash_on_delivery'] ?? null;
        $insurance = $data['insurance'] ?? null;
        $coverAddress = $data['cover_address'] ?? null;

        return new self(
            true,
            is_bool($cod) ? $cod : null,
            true === ($data['cod_requires_insurance'] ?? null) && true === $cod,
            is_bool($insurance) ? $insurance : null,
            $types,
            is_bool($coverAddress) ? $coverAddress : null,
        );
    }

    /**
     * Plain array form for the snapshot cache; fromArray() reverses it.
     *
     * @return array{reported: bool, cash_on_delivery: bool|null, cod_requires_insurance: bool, insurance: bool|null, unavailable_shipment_types: list<string>, cover_address: bool|null}
     */
    public function toArray(): array
    {
        return [
            'reported' => $this->reported,
            'cash_on_delivery' => $this->cashOnDelivery,
            'cod_requires_insurance' => $this->codRequiresInsurance,
            'insurance' => $this->insurance,
            'unavailable_shipment_types' => array_map(static fn (ShipmentType $type): string => $type->value, $this->unavailableShipmentTypes),
            'cover_address' => $this->coverAddress,
        ];
    }

    /**
     * @return list<ShipmentType>
     */
    public function getUnavailableShipmentTypes(): array
    {
        return $this->unavailableShipmentTypes;
    }

    /** Whether the account explicitly refuses the shipment type; false when unknown. */
    public function refusesShipmentType(ShipmentType $type): bool
    {
        return in_array($type, $this->unavailableShipmentTypes, true);
    }
}
