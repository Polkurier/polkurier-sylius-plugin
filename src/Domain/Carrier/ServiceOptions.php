<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * What one account's carrier list says a service offers beyond the basics (pre-R6 slice P13): the
 * additional service flags of `additional_data.courierservice` and the carrier-specific fields of
 * `additional_data.additional_fields`.
 *
 * Stored in the catalog snapshot next to the carrier under the key `options`, read tolerantly (D10): a
 * snapshot fetched before P13 or a garbled block gives "unknown", and the shipment draft then reports
 * that the options are unverified instead of guessing. Flags are keyed by their `create_order` code
 * (the adapter maps the catalog's `END_OF_WEEK_COLLECTION` to `WEEK_COLLECTION`); `COVER_ADDRESS_SENDER`
 * stays in ServiceCapabilities (P11a). A required field the adapter could not read sets $fieldsComplete
 * to false, so the draft fails closed rather than sending a shipment without it. fromArray() never throws.
 *
 * @internal
 */
final class ServiceOptions
{
    public const MAX_FIELDS = 12;

    public const MAX_FLAGS = 32;

    /** @var array<string, array{available: bool, default: bool}> */
    private readonly array $flags;

    /** @var array<string, AdditionalFieldDefinition> */
    private readonly array $fields;

    /**
     * @param bool         $reported       whether the account reported the service's additional data at all
     * @param array<mixed> $flags          `create_order` service code => ['available' => bool, 'default' => bool]
     * @param array<mixed> $fields         list of AdditionalFieldDefinition
     * @param bool         $fieldsComplete false when a required field could not be read
     *
     * @throws InvalidCarrierException when a flag code or a field breaks the invariants
     */
    public function __construct(
        public readonly bool $reported = false,
        array $flags = [],
        array $fields = [],
        public readonly bool $fieldsComplete = true,
    ) {
        if (count($flags) > self::MAX_FLAGS) {
            throw InvalidCarrierException::forField('courierservice');
        }
        $cleanFlags = [];
        foreach ($flags as $code => $flag) {
            if (!is_string($code) || !Carrier::isValidCode($code) || !is_array($flag) || !is_bool($flag['available'] ?? null) || !is_bool($flag['default'] ?? null)) {
                throw InvalidCarrierException::forField('courierservice');
            }
            $cleanFlags[$code] = ['available' => $flag['available'], 'default' => $flag['default'] && $flag['available']];
        }

        if (!array_is_list($fields) || count($fields) > self::MAX_FIELDS) {
            throw InvalidCarrierException::forField('additional_fields');
        }
        $cleanFields = [];
        foreach ($fields as $field) {
            if (!$field instanceof AdditionalFieldDefinition || isset($cleanFields[$field->name])) {
                throw InvalidCarrierException::forField('additional_fields');
            }
            $cleanFields[$field->name] = $field;
        }

        $this->flags = $cleanFlags;
        $this->fields = $cleanFields;
    }

    /** Nothing reported: the draft reports the options as unverified when the capabilities are known. */
    public static function unknown(): self
    {
        return new self();
    }

    /**
     * Rebuilds the options from toArray() output; anything unreadable becomes "unknown" instead of an error.
     * A field that no longer reads makes the whole set incomplete, never silently optional.
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || true !== ($data['reported'] ?? null)) {
            return self::unknown();
        }

        $flags = [];
        $rawFlags = $data['flags'] ?? [];
        foreach (is_array($rawFlags) ? $rawFlags : [] as $code => $flag) {
            if (is_string($code) && Carrier::isValidCode($code) && is_array($flag) && is_bool($flag['available'] ?? null) && is_bool($flag['default'] ?? null) && count($flags) < self::MAX_FLAGS) {
                $flags[$code] = ['available' => $flag['available'], 'default' => $flag['default']];
            }
        }

        $complete = true === ($data['fields_complete'] ?? null);
        $fields = [];
        $names = [];
        $rawFields = $data['fields'] ?? [];
        foreach (is_array($rawFields) ? $rawFields : [] as $rawField) {
            try {
                $field = AdditionalFieldDefinition::fromArray($rawField);
            } catch (InvalidCarrierException) {
                $complete = false;

                continue;
            }
            if (isset($names[$field->name]) || count($fields) >= self::MAX_FIELDS) {
                $complete = false;

                continue;
            }
            $names[$field->name] = true;
            $fields[] = $field;
        }

        return new self(true, $flags, $fields, $complete);
    }

    /**
     * Plain array form for the snapshot cache; fromArray() reverses it.
     *
     * @return array{reported: bool, flags: array<string, array{available: bool, default: bool}>, fields: list<array<string, mixed>>, fields_complete: bool}
     */
    public function toArray(): array
    {
        return [
            'reported' => $this->reported,
            'flags' => $this->flags,
            'fields' => array_values(array_map(static fn (AdditionalFieldDefinition $field): array => $field->toArray(), $this->fields)),
            'fields_complete' => $this->fieldsComplete,
        ];
    }

    /**
     * Whether the service offers a flag: null when nothing was reported, false when the list reports
     * the service's options but not this flag, or reports it unavailable.
     */
    public function flagAvailable(string $code): ?bool
    {
        if (!$this->reported) {
            return null;
        }

        return $this->flags[$code]['available'] ?? false;
    }

    /** Whether the list marks an available flag as the carrier's default (shown as a hint only, D4). */
    public function flagDefault(string $code): bool
    {
        return $this->flags[$code]['default'] ?? false;
    }

    /**
     * @return array<string, array{available: bool, default: bool}>
     */
    public function getFlags(): array
    {
        return $this->flags;
    }

    /**
     * @return list<AdditionalFieldDefinition>
     */
    public function getFields(): array
    {
        return array_values($this->fields);
    }

    public function field(string $name): ?AdditionalFieldDefinition
    {
        return $this->fields[$name] ?? null;
    }
}
