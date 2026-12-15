<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Additional services the plugin lets a merchant order (`create_order.courierservice`, pre-R6 slice P13).
 *
 * A whitelist, not the SDK's full list: values are the `create_order` codes (PDF v1.14 ADDITIONAL_SERVICE
 * table, plus the "out for delivery" recipient SMS confirmed on the test API on 2026-12-08). Left out on
 * purpose (ADR-0011, "Rozszerzenie białej listy"): `COVER_ADDRESS_SENDER` (ordered by the `cover_address`
 * block, P11a), `LABELLESS` (changes the label flow, R7), `DELIVERY_TO_TIME` (forced by the service for
 * timed products), the SMS variants with the sender's name (need an account setting), `DOSTAWA_DO_RAK_WLASNYCH`
 * (same service as `HAND_DELIVERY`), `ADR` (dangerous goods need more than a flag), and `CHECK_CONTENT`,
 * `PHONE_NOTIFICATION_COLLECTION` and the freight flags (`DO_NOT_STACK`, lifts, side loading), which the
 * service rejects or drops for almost every carrier. The account's carrier list reports availability for
 * every case except the two recipient SMS (`docs/reference/polkurier-api-r4-answers.md` §6), which the
 * service applies to every carrier except the UPS products it silently skips.
 *
 * Case order is the order of the codes on the wire, so it is part of the request fingerprint: insert new
 * cases, never reorder existing ones.
 *
 * @internal
 */
enum AdditionalService: string
{
    case SmsNotificationRecipient = 'SMS_NOTIFICATION_RECIPIENT';
    case SmsOutForDelivery = 'SMS_NOTIFICATION_RECIPIENT_ORDER_ISSUED_FOR_DELIVERY';
    case CourierWithLabel = 'COURIER_WITH_LABEL';
    case WeekCollection = 'WEEK_COLLECTION';
    case ReturnOfDocuments = 'ROD';
    case BringingDeliveredParcel = 'BRINGING_DELIVERED_PARCEL';
    case SaturdayDelivery = 'SATURDAY_DELIVERY';
    case PhoneNotificationRecipient = 'PHONE_NOTIFICATION_RECIPIENT';
    case Tires = 'TIRES';
    case HandDelivery = 'HAND_DELIVERY';
    case HandleWithCare = 'HANDLE_WITH_CARE';

    /**
     * UPS products for which the service accepts a recipient SMS flag but orders and charges nothing
     * (service code, checked 2026-12-14: test API valuation + Polkurier backend skip list; foreign UPS products and UPS_EX are not on the list).
     */
    public const SMS_SKIPPING_SERVICES = ['UPS', 'UPS_ES', 'UPS_E', 'UPS_EP', 'UPS_AP_POINT_COURIER', 'UPS_AP_POINT_POINT', 'UPS_AP_COURIER_POINT'];

    /** Whether the carrier list reports this service's availability, so the draft can check it locally. */
    public function isCatalogChecked(): bool
    {
        return !$this->requiresRecipientMobile();
    }

    /**
     * Whether the service sends a text message to the recipient, so it needs a Polish mobile number: the
     * service would accept the order and charge for a message it cannot send.
     */
    public function requiresRecipientMobile(): bool
    {
        return match ($this) {
            self::SmsNotificationRecipient, self::SmsOutForDelivery => true,
            default => false,
        };
    }

    /**
     * Whether the Polkurier service would accept this flag for the given product and silently drop it, so the
     * plugin must not offer it there.
     *
     * @param string $serviceCode Polkurier service code of the shipment (`servicecode`)
     */
    public function isSkippedBy(string $serviceCode): bool
    {
        return $this->requiresRecipientMobile() && \in_array($serviceCode, self::SMS_SKIPPING_SERVICES, true);
    }

    /** Services a channel may enable by default (D3): ones that make sense for every parcel. */
    public function isChannelDefaultCandidate(): bool
    {
        return self::SmsNotificationRecipient === $this || self::CourierWithLabel === $this;
    }
}
