<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

/**
 * Recognised reason of a Polkurier create_order refusal (ADR-0029).
 *
 * The SDK adapter sets a case either from an allow-listed, fully anchored message template of a code-less refusal (the
 * two address reasons) or from a dedicated create_order error code: ADDITIONAL_SERVICE_UNAVAILABLE (23, verified on
 * API 1.18.0 and 1.19.0) and the codes of K4 phase 2 (API 1.19.0; per-code verification status in docs/api-contracts.md, section 6.5). The
 * application stores only this code in the attempt history and shows a translated message. Every case listed here is
 * raised by the API before the order is saved, money is taken or a carrier is called, so a refusal carrying it proves
 * nothing was created. A text that matches no template keeps the strict, reconcile-first handling of ADR-0013 D8.
 *
 * @internal
 */
enum RefusalReason: string
{
    /** The postcode of an address is not in the Polkurier postcode database. */
    case PostcodeUnknown = 'postcode_unknown';

    /** The city of an address does not match its postcode. */
    case CityPostcodeMismatch = 'city_postcode_mismatch';

    /**
     * ADDITIONAL_SERVICE_UNAVAILABLE (23): weekend delivery (WEEK_COLLECTION), the only service the API checks this
     * way, is available only to an InPost parcel locker and only from Thursday 18:00 to Friday evening. Raised while
     * the order is built, before it is saved, charged or sent to a carrier, sandbox included (API owner, from the API
     * code, 2026-12-13).
     */
    case AdditionalServiceUnavailable = 'additional_service_unavailable';

    /** INSUFFICIENT_FUNDS (44): the prepaid balance is below this order's gross price; nothing was charged or reserved. */
    case InsufficientFunds = 'insufficient_funds';

    /** CARRIER_UNAVAILABLE (45): the account cannot use the requested carrier service. */
    case CarrierUnavailable = 'carrier_unavailable';

    /** ORDER_VALUATION_FAILED (46): the API could not price the order; a resend cannot duplicate it. */
    case OrderValuationFailed = 'order_valuation_failed';

    /** MULTI_PICKUP_UNAVAILABLE (47): a multi-parcel pickup was requested but is not available for this order. */
    case MultiPickupUnavailable = 'multi_pickup_unavailable';

    /** COD_REQUIRED (48): the account sends cash on delivery only, with an amount at least the order's gross price. */
    case CodRequired = 'cod_required';

    /**
     * FORBIDDEN (403) on create_order: the account is blocked (unverified contact data, deactivation requested,
     * verification lock) or may not call the method. Every path is checked before the order is built (API owner,
     * 2026-12-13).
     */
    case AccountBlocked = 'account_blocked';

    /** Translation key (domain "messages") of the short admin label of this reason. */
    public function translationKey(): string
    {
        return 'polkurier_sylius.refusal_reason.' . $this->value;
    }

    /**
     * What the refusal is about, for the bulk run policy (ADR-0028 K10): one order, the whole account, or one carrier
     * service of the account. An insufficient balance is account-wide even though a cheaper order might still pass:
     * the balance only falls during a run, and a result that depends on row order would be hard to read.
     */
    public function scope(): RefusalScope
    {
        return match ($this) {
            self::InsufficientFunds, self::AccountBlocked => RefusalScope::Account,
            self::CarrierUnavailable => RefusalScope::AccountCarrier,
            self::PostcodeUnknown, self::CityPostcodeMismatch, self::OrderValuationFailed, self::MultiPickupUnavailable, self::CodRequired, self::AdditionalServiceUnavailable => RefusalScope::Order,
        };
    }
}
