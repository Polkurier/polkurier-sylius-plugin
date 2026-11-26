<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * One carrier-specific field a service asks for in `create_order.additional_fields` (pre-R6 slice P13).
 *
 * Read from `available_carriers` `additional_data.additional_fields[]` by the catalog adapters and kept in
 * the carrier snapshot inside ServiceOptions. The values come from an untrusted API and end up as form
 * field keys and labels in the admin panel, so the constructor refuses anything that does not have a
 * strict shape: the name is used as a form key and an API key, the labels are printable single lines of
 * bounded length and a choice field has at least one option. Cleaning raw API text is the adapter's job;
 * this class only refuses what is still invalid. The API's description texts are not kept.
 *
 * @internal
 */
final class AdditionalFieldDefinition
{
    /** Shape of a field name (assumed from the PDF example `external_transport_security`). */
    public const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,39}\z/';

    /** Shape of a choice value (assumed from the PDF example `LACK_OF_SECURING_FEATURES`). */
    public const OPTION_VALUE_PATTERN = '/^[A-Za-z0-9_.\-]{1,40}\z/';

    public const LABEL_MAX_LENGTH = 80;

    public const MAX_OPTIONS = 40;

    /** @var array<string, string> */
    private readonly array $options;

    /**
     * @param string                $name     key sent in `additional_fields`
     * @param string                $label    label to show the admin, already cleaned
     * @param AdditionalFieldType   $type     choice or free text
     * @param bool                  $required whether the API reported the field as required
     * @param array<mixed>          $options  choice value => label, for a choice field only
     *
     * @throws InvalidCarrierException when a value breaks the invariants above
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly AdditionalFieldType $type,
        public readonly bool $required = false,
        array $options = [],
    ) {
        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw InvalidCarrierException::forField('additional_fields.name');
        }
        if (!self::isValidLabel($label)) {
            throw InvalidCarrierException::forField('additional_fields.label');
        }

        $clean = [];
        foreach ($options as $value => $optionLabel) {
            // PHP stores a numeric string key such as "1" as an integer; it is still a valid choice value.
            $value = (string) $value;
            if (1 !== preg_match(self::OPTION_VALUE_PATTERN, $value) || !is_string($optionLabel) || !self::isValidLabel($optionLabel)) {
                throw InvalidCarrierException::forField('additional_fields.options');
            }
            $clean[$value] = $optionLabel;
        }
        if (AdditionalFieldType::Select === $type && ([] === $clean || count($clean) > self::MAX_OPTIONS)) {
            throw InvalidCarrierException::forField('additional_fields.options');
        }
        if (AdditionalFieldType::Text === $type && [] !== $clean) {
            throw InvalidCarrierException::forField('additional_fields.options');
        }
        $this->options = $clean;
    }

    /**
     * Rebuilds a definition from toArray() output.
     *
     * @throws InvalidCarrierException when the array is not a definition written by toArray()
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            throw InvalidCarrierException::forField('additional_fields');
        }
        $name = $data['name'] ?? null;
        $label = $data['label'] ?? null;
        $type = is_string($data['type'] ?? null) ? AdditionalFieldType::tryFrom($data['type']) : null;
        $required = $data['required'] ?? null;
        $options = $data['options'] ?? null;
        if (!is_string($name) || !is_string($label) || null === $type || !is_bool($required) || !is_array($options)) {
            throw InvalidCarrierException::forField('additional_fields');
        }

        return new self($name, $label, $type, $required, $options);
    }

    /**
     * Plain array form for the snapshot cache; fromArray() reverses it.
     *
     * @return array{name: string, label: string, type: string, required: bool, options: array<string, string>}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'type' => $this->type->value,
            'required' => $this->required,
            'options' => $this->options,
        ];
    }

    /**
     * @return array<string, string> choice value => label; empty for a text field
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /** Whether a value may be sent for this field (a listed option, or any text for a text field). */
    public function accepts(string $value): bool
    {
        return AdditionalFieldType::Text === $this->type || array_key_exists($value, $this->options);
    }

    private static function isValidLabel(string $label): bool
    {
        return '' !== trim($label) &&
            $label === trim($label) &&
            1 === preg_match('//u', $label) &&
            mb_strlen($label) <= self::LABEL_MAX_LENGTH &&
            1 !== preg_match('/[\x00-\x1F\x7F]/', $label);
    }
}
