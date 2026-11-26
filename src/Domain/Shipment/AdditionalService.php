<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Additional services the plugin lets a merchant order (`create_order.courierservice`, pre-R6 slice P13).
 *
 * A whitelist, not the SDK's full list: values are the `create_order` codes (PDF v1.14 ADDITIONAL_SERVICE
 * table). Left out on purpose: `COVER_ADDRESS_SENDER` (ordered by the `cover_address` block, P11a),
 * `LABELLESS` (changes the label flow, R7), `DELIVERY_TO_TIME` (forced by the service for timed
 * products), the SMS variants with the sender's name (need an account setting) and the SDK-only codes
 * the PDF does not list. The account's carrier list reports availability for every case except the
 * recipient SMS (`docs/reference/polkurier-api-r4-answers.md` §6), which the API checks on its own.
 *
 * @internal
 */
enum AdditionalService: string
{
    case SmsNotificationRecipient = 'SMS_NOTIFICATION_RECIPIENT';
    case CourierWithLabel = 'COURIER_WITH_LABEL';
    case WeekCollection = 'WEEK_COLLECTION';
    case ReturnOfDocuments = 'ROD';
    case BringingDeliveredParcel = 'BRINGING_DELIVERED_PARCEL';
    case SaturdayDelivery = 'SATURDAY_DELIVERY';
    case PhoneNotificationRecipient = 'PHONE_NOTIFICATION_RECIPIENT';
    case Tires = 'TIRES';
    case HandDelivery = 'HAND_DELIVERY';
    case HandleWithCare = 'HANDLE_WITH_CARE';

    /** Whether the carrier list reports this service's availability, so the draft can check it locally. */
    public function isCatalogChecked(): bool
    {
        return self::SmsNotificationRecipient !== $this;
    }

    /** Services a channel may enable by default (D3): ones that make sense for every parcel. */
    public function isChannelDefaultCandidate(): bool
    {
        return self::SmsNotificationRecipient === $this || self::CourierWithLabel === $this;
    }
}
