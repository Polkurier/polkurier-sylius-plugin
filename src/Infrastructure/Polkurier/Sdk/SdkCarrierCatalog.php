<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\CarrierCatalog;
use Polkurier\SyliusPlugin\Application\Port\Result\CarrierListResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldDefinition;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldType;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Carrier\InvalidCarrierException;
use Polkurier\SyliusPlugin\Domain\Carrier\PickupRules;
use Polkurier\SyliusPlugin\Domain\Carrier\PointRequirement;
use Polkurier\SyliusPlugin\Domain\Carrier\ServiceCapabilities;
use Polkurier\SyliusPlugin\Domain\Carrier\ServiceOptions;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer\DisplayText;
use Polkurier\Webservice\Dto\Request\Courier\AvailableCarriersMessage;
use Polkurier\Webservice\Dto\Response\Carrier\AdditionalData\AdditionalField;
use Polkurier\Webservice\Dto\Response\Carrier\AdditionalData as SdkAdditionalData;
use Polkurier\Webservice\Dto\Response\Carrier as SdkCarrier;
use Polkurier\Webservice\Enum\Courier\AdditionalFieldTypeEnum;
use Polkurier\Webservice\Enum\Courier\PointRequirementEnum;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * CarrierCatalog of the `http` transport: one `available_carriers` call through the SDK (ADR-0008, decision 5).
 *
 * The call asks for `additional_data`, so the pickup point requirements arrive in the same request.
 * It runs through SdkCallExecutor and therefore obeys the host allowlist, the shared rate-limit guard
 * and the sanitized error taxonomy. The SDK reads the response leniently (unknown enum values become
 * null, numbers become strings, non-object entries vanish), so this adapter treats every entry as
 * untrusted: codes must have the documented shape, names are cleaned and cut, duplicates and entries
 * beyond MAX_ENTRIES are dropped. Dropped entries are only counted, in the result and in the log;
 * their values are never echoed. An absent or unrecognised `points_map` value becomes
 * PointRequirement::Unknown, which never qualifies a service as a point service.
 *
 * Capabilities (ADR-0011 D10) come from the same `additional_data`. Only `additional_data` present
 * together with `points_map` absent means a courier service (documented `points_map: null`): both
 * points None (only when the entry also carries other data, because the SDK reads a garbled
 * `points_map` as null too, which must never become "courier"). Without `additional_data` everything stays unknown. The SDK reads a missing flag as
 * false, so a shipment type counts as unavailable only on an explicit false, and when every reported
 * type is false the whole list is treated as unknown. The API's description texts are never kept.
 *
 * The `pickup` block becomes PickupRules (ADR-0011 P10): reported when present, a flag true only on an
 * explicit true; a missing or unreadable block leaves the rules unknown.
 *
 * Service options (P13) come from `courierservice` (every listed flag except COVER_ADDRESS_SENDER, keyed
 * by its `create_order` code: the catalog's END_OF_WEEK_COLLECTION is WEEK_COLLECTION there) and from
 * `additional_fields`. They are reported under the same rule as the capabilities. A field that cannot be
 * read (bad name, unknown type, a choice without options) is dropped when optional; when it was required
 * the set is marked incomplete so the draft fails closed. `enabled` and the description texts are ignored.
 *
 * @internal
 */
final class SdkCarrierCatalog implements CarrierCatalog
{
    /** Upper bound of entries kept from one response; the platform offers a few dozen services. */
    public const MAX_ENTRIES = 300;

    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function listCarriers(ApiProfile $profile): CarrierListResult
    {
        $correlationId = CorrelationId::generate();

        /** @var array<mixed> $entries */
        $entries = $this->executor->execute(
            $profile,
            ApiOperation::AvailableCarriers,
            static fn (PolkurierWebservice $webservice): array => $webservice->courier()->getAvailableCarriers(
                new AvailableCarriersMessage(additionalData: true),
            ),
            $correlationId,
        );

        $carriers = [];
        $rejected = 0;
        foreach ($entries as $entry) {
            $carrier = $entry instanceof SdkCarrier && count($carriers) < self::MAX_ENTRIES ? self::toDomain($entry) : null;
            if (null === $carrier || isset($carriers[$carrier->getCode()])) {
                ++$rejected;

                continue;
            }
            $carriers[$carrier->getCode()] = $carrier;
        }

        if ($rejected > 0) {
            $this->logger->warning('Polkurier carrier list contained entries that were dropped.', [
                'correlation_id' => $correlationId,
                'operation' => ApiOperation::AvailableCarriers->value,
                'host' => $profile->getHost(),
                'environment' => $profile->getEnvironment()->value,
                'rejected_entries' => $rejected,
                'accepted_entries' => count($carriers),
            ]);
        }

        return new CarrierListResult(array_values($carriers), false, $rejected);
    }

    private static function toDomain(SdkCarrier $entry): ?Carrier
    {
        if (!Carrier::isValidCode($entry->serviceCode)) {
            return null;
        }

        $additionalData = $entry->additionalData;
        $pointsMap = $additionalData?->pointsMap;
        // The only courier signal: additional_data present, points_map null (docs/api-contracts.md).
        // The SDK also yields null for a garbled points_map (string, number, empty list), so the
        // signal counts only when the entry carries other real data: bare garbage stays Unknown.
        $courier = null !== $additionalData && null === $pointsMap && self::hasCapabilityData($additionalData);

        try {
            return new Carrier(
                $entry->serviceCode,
                DisplayText::singleLine($entry->name, Carrier::NAME_MAX_LENGTH) ?? $entry->serviceCode,
                $entry->foreignShipments,
                $courier ? PointRequirement::None : self::requirement($pointsMap?->recipientPoint),
                $courier ? PointRequirement::None : self::requirement($pointsMap?->senderPoint),
                self::providers($pointsMap?->availableProviders ?? []),
                self::capabilities($additionalData),
                self::pickupRules($additionalData),
                self::options($additionalData),
            );
        } catch (InvalidCarrierException) {
            return null;
        }
    }

    private static function hasCapabilityData(SdkAdditionalData $data): bool
    {
        return null !== $data->cod || null !== $data->insurance || null !== $data->shipmentType ||
            null !== $data->pickup || null !== $data->courierService;
    }

    /**
     * Reads the `pickup` block: reported when the entry has one (an empty `{}` of a point service
     * counts), every flag true only on an explicit true. Never rejects the entry.
     */
    private static function pickupRules(?SdkAdditionalData $data): PickupRules
    {
        $pickup = $data?->pickup;
        if (null === $pickup) {
            // The SDK hydrates an empty `pickup: {}` (point services) to null, same as a missing block.
            // With other real capability data on the entry the block was most likely the empty one, so
            // it counts as reported with nothing required. Failing open is low risk: create_order rejects
            // a missing required date (NO_INPUT_OBJECT) instead of creating a wrong shipment, whereas
            // "unknown" would warn on every point service. No additional data at all stays unknown.
            return null !== $data && (null !== $data->cod || null !== $data->insurance || null !== $data->shipmentType)
                ? new PickupRules(true)
                : PickupRules::unknown();
        }

        return new PickupRules(
            true,
            true === $pickup->pickupDate?->required,
            true === $pickup->pickupTimeFrom?->required || true === $pickup->pickupTimeTo?->required,
            true === $pickup->noCourierOrder?->available,
            true === $pickup->noCourierOrder?->default,
        );
    }

    private static function capabilities(?SdkAdditionalData $data): ServiceCapabilities
    {
        // Reported only when the entry carries at least one capability block; additional_data holding
        // nothing but points_map (or garbage) leaves every rule unknown (owner decision 5 of P8).
        if (null === $data || (null === $data->cod && null === $data->insurance && null === $data->shipmentType && null === $data->courierService?->coverSenderAddress)) {
            return ServiceCapabilities::unknown();
        }

        $cod = $data->cod;

        return new ServiceCapabilities(
            true,
            $cod?->available,
            true === $cod?->available && $cod->requireInsurance,
            $data->insurance?->available,
            self::unavailableTypes($data),
            $data->courierService?->coverSenderAddress?->available,
        );
    }

    /**
     * Reads the additional service flags and carrier fields. Reported under the same rule as the
     * capabilities: additional_data carrying at least one real block (or a field list).
     */
    private static function options(?SdkAdditionalData $data): ServiceOptions
    {
        if (null === $data || (!self::hasCapabilityData($data) && [] === $data->additionalFields)) {
            return ServiceOptions::unknown();
        }

        $service = $data->courierService;
        $listed = null === $service ? [] : [
            'ROD' => $service->returnOfDocuments,
            'BRINGING_DELIVERED_PARCEL' => $service->carryIn,
            'COURIER_WITH_LABEL' => $service->courierBringsLabel,
            'SATURDAY_DELIVERY' => $service->saturdayDelivery,
            'PHONE_NOTIFICATION_RECIPIENT' => $service->phoneCallBeforeDelivery,
            'TIRES' => $service->tires,
            'HAND_DELIVERY' => $service->handDelivery,
            'WEEK_COLLECTION' => $service->weekendDelivery,
            'LABELLESS' => $service->labelless,
            'HANDLE_WITH_CARE' => $service->handleWithCare,
            'DELIVERY_TO_TIME' => $service->deliveryByTime,
        ];
        $flags = [];
        foreach ($listed as $code => $property) {
            if (null !== $property && Carrier::isValidCode($code)) {
                $flags[$code] = ['available' => $property->available, 'default' => $property->default];
            }
        }

        $fields = [];
        $complete = true;
        foreach (array_values($data->additionalFields) as $index => $raw) {
            $required = $raw instanceof AdditionalField && $raw->required;
            $field = $raw instanceof AdditionalField && $index < ServiceOptions::MAX_FIELDS ? self::field($raw) : null;
            if (null === $field || isset($fields[$field->name])) {
                $complete = $complete && !$required;

                continue;
            }
            $fields[$field->name] = $field;
        }

        try {
            return new ServiceOptions(true, $flags, array_values($fields), $complete);
        } catch (InvalidCarrierException) {
            return ServiceOptions::unknown();
        }
    }

    /** One field definition, or null when it cannot be represented (the caller decides by `required`). */
    private static function field(AdditionalField $field): ?AdditionalFieldDefinition
    {
        $type = match ($field->type) {
            AdditionalFieldTypeEnum::Select => AdditionalFieldType::Select,
            AdditionalFieldTypeEnum::Text => AdditionalFieldType::Text,
            default => null,
        };
        if (null === $type) {
            return null;
        }

        $options = [];
        if (AdditionalFieldType::Select === $type) {
            foreach ($field->options ?? [] as $option) {
                $options[$option->value] = DisplayText::singleLine($option->label, AdditionalFieldDefinition::LABEL_MAX_LENGTH) ?? $option->value;
            }
        }

        try {
            return new AdditionalFieldDefinition(
                $field->name,
                DisplayText::singleLine($field->label, AdditionalFieldDefinition::LABEL_MAX_LENGTH) ?? $field->name,
                $type,
                $field->required,
                $options,
            );
        } catch (InvalidCarrierException) {
            return null;
        }
    }

    /**
     * @return list<ShipmentType>
     */
    private static function unavailableTypes(SdkAdditionalData $data): array
    {
        $reported = [
            ShipmentType::Envelope->value => $data->shipmentType?->envelope?->available,
            ShipmentType::Box->value => $data->shipmentType?->box?->available,
            ShipmentType::Palette->value => $data->shipmentType?->palette?->available,
        ];
        $reported = array_filter($reported, static fn (?bool $available): bool => null !== $available);
        $unavailable = array_keys(array_filter($reported, static fn (bool $available): bool => !$available));

        // Every reported type false looks like missing keys read as false by the SDK: treat as unknown.
        if ([] === $unavailable || count($unavailable) === count($reported)) {
            return [];
        }

        return array_map(static fn (string|int $value): ShipmentType => ShipmentType::from((string) $value), $unavailable);
    }

    private static function requirement(?PointRequirementEnum $value): PointRequirement
    {
        return match ($value) {
            PointRequirementEnum::None => PointRequirement::None,
            PointRequirementEnum::Optional => PointRequirement::Optional,
            PointRequirementEnum::Required => PointRequirement::Required,
            null => PointRequirement::Unknown,
        };
    }

    /**
     * @param array<mixed> $providers
     *
     * @return list<string>
     */
    private static function providers(array $providers): array
    {
        // A list, not array keys: PHP would turn a numeric code such as "5" into an integer key.
        $accepted = [];
        foreach ($providers as $provider) {
            if (is_string($provider) && Carrier::isValidCode($provider) && !in_array($provider, $accepted, true)) {
                $accepted[] = $provider;
            }
            if (count($accepted) >= Carrier::MAX_POINT_PROVIDERS) {
                break;
            }
        }

        return $accepted;
    }
}
