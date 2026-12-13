<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * One finding of the local shipment validation.
 *
 * $path uses the API field names (`recipient.phone`, `packs[0].weight`, `COD.codbankaccount`), the
 * same form the SDK and the service use, so findings from all validation layers can be shown side by
 * side. It never carries the offending value: drafts hold personal data and problems end up in logs
 * and admin messages. $code is a stable machine identifier for translations and tests.
 *
 * @internal
 */
final class Problem
{
    public const REQUIRED = 'required';

    public const TOO_LONG = 'too_long';

    public const TOO_SHORT = 'too_short';

    public const INVALID_FORMAT = 'invalid_format';

    public const UNKNOWN_COUNTRY = 'unknown_country';

    public const NOT_POSITIVE = 'not_positive';

    public const OUT_OF_RANGE = 'out_of_range';

    public const UNSUPPORTED_CURRENCY = 'unsupported_currency';

    public const ABOVE_DOCUMENTED_LENGTH = 'above_documented_length';

    /** Draft level (ADR-0011): required configuration missing, e.g. no default sender or mapped service. */
    public const NOT_CONFIGURED = 'not_configured';

    /** Draft level (ADR-0014 D1): the order state does not allow a Polkurier order (neither `new` nor `fulfilled`). */
    public const ORDER_NOT_NEW = 'order_not_new';

    /** Draft level (ADR-0014 D1): the shipment state does not allow a Polkurier order (neither `ready` nor `shipped`). */
    public const SHIPMENT_NOT_READY = 'shipment_not_ready';

    /** Draft level (ADR-0014 D2): the shipment is already marked as shipped in Sylius; a warning, creating needs an acknowledgement. */
    public const ALREADY_SHIPPED = 'already_shipped';

    /** Draft level (ADR-0014 D3): the Sylius shipment already has a tracking code, which the waybill will not replace; a warning. */
    public const TRACKING_PRESENT = 'tracking_present';

    /** Draft level (D11): the order is not paid and has no cash on delivery; a warning. */
    public const UNPAID = 'unpaid';

    /** Draft level (D2): the street line could not be split with certainty. */
    public const UNCERTAIN_SPLIT = 'uncertain_split';

    /**
     * Draft level (ADR-0014 W3-D1): the order recipient data changed after the admin's recipient edit, so the whole
     * recipient override was ignored and the order values are used; a warning on the `recipient` path.
     */
    public const STALE_OVERRIDE = 'stale_override';

    /**
     * Draft level (D6, P7): the order has more than one shipment, so the cash on delivery amount taken
     * from the order total would be collected more than once; a warning until the admin enters it.
     */
    public const MULTIPLE_SHIPMENTS = 'multiple_shipments';

    /**
     * Draft level (ADR-0024 H6, H7): the shipment already has other live Polkurier orders, so the order total is not
     * taken for this one: cash on delivery switched on by hand needs a typed amount (`COD.codamount`, an error) and the
     * channel's order-total insurance is skipped (`insurance`, a warning).
     */
    public const ADDITIONAL_ORDER = 'additional_order';

    /** Draft level (ADR-0011 P8): the service does not support what the draft asks for (COD, insurance, a shipment type, a point). */
    public const NOT_AVAILABLE = 'not_available';

    /** Draft level (ADR-0011 P8): the recipient is abroad and the service does not ship abroad. */
    public const FOREIGN_NOT_SUPPORTED = 'foreign_not_supported';

    /** Draft level (ADR-0011 P8): no carrier list (or one without capabilities) for the active account; a warning. */
    public const UNVERIFIED = 'unverified';

    /** Draft level (ADR-0011 P8): the active account's carrier list does not contain the service; a warning. */
    public const SERVICE_UNAVAILABLE = 'service_unavailable';

    /** Draft level (ADR-0011 P10): the chosen pickup day has passed; the choice is ignored. */
    public const EXPIRED = 'expired';

    /**
     * Draft level (ADR-0011 P10): the pickup was chosen for another service, shipment type or postcode;
     * the choice is ignored, a warning.
     */
    public const STALE = 'stale';

    /**
     * Draft level (ADR-0011 P11): a stored recipient point belongs to another network than the mapped
     * service, another country than the delivery address or another transport; it is not sent, a warning.
     */
    public const POINT_MISMATCH = 'point_mismatch';

    /**
     * Draft level (ADR-0011 P11): the recipient point was confirmed in the other API environment than the
     * channel's active one; it is sent, a warning.
     */
    public const OTHER_ENVIRONMENT = 'other_environment';

    /**
     * Draft level (ADR-0011 P11a): the active account's carrier list reports the service's capabilities but
     * not whether it offers what the draft asks for (e.g. the label address in a list stored before P11a);
     * a warning, the API may still refuse it.
     */
    public const UNREPORTED = 'unreported';

    /**
     * Request or draft level (P13): the plugin cannot handle what is asked or required, e.g. an additional
     * service outside its whitelist or a required carrier field the carrier list describes in a form the
     * plugin could not read.
     */
    public const UNSUPPORTED = 'unsupported';

    /**
     * Request level (P13 S2): a recipient SMS notification needs a Polish mobile number of the recipient
     * (service validator, `docs/api-contracts.md` Q25); reported on `courierservice.<code>` of each SMS service
     * the request orders (AdditionalService::requiresRecipientMobile()).
     */
    public const RECIPIENT_NOT_MOBILE = 'recipient_not_mobile';

    public function __construct(
        public readonly string $path,
        public readonly string $code,
        public readonly Severity $severity = Severity::Error,
    ) {
    }

    public function isError(): bool
    {
        return Severity::Error === $this->severity;
    }
}
