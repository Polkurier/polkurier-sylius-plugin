<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Field limits the plugin enforces before a shipment reaches Polkurier.
 *
 * Each value is the most restrictive of the PDF v1.14, SDK 2.0.1 and the service code, because the
 * service silently truncates or rewrites some fields instead of rejecting them (`docs/api-contracts.md`
 * 6.5, ADR-0011 "Rozbieżności"). Lengths count characters unless the name says bytes.
 *
 * @internal
 */
final class WireLimits
{
    /** PDF: 30 characters; the service cuts silently, so the plugin fits it itself, counted in UTF-8 bytes. */
    public const DESCRIPTION_MAX_BYTES = 30;

    /**
     * Name of an account in the Polkurier account book: the column is varchar(10) without strict mode, so the service
     * cuts a longer name silently and neither validates nor reports it (`docs/api-contracts.md` 7a). Counted in characters.
     */
    public const BANK_ACCOUNT_BOOK_NAME_MAX_LENGTH = 10;

    public const COMPANY_MAX_LENGTH = 35;

    public const PERSON_MAX_LENGTH = 35;

    /** The service keeps fewer than three letters or digits in a name as missing; Polish letters do not count. */
    public const PERSON_MIN_ALPHANUMERIC = 3;

    /** Street with house and flat number joined: the service column holds 35 characters. */
    public const JOINED_STREET_MAX_LENGTH = 35;

    public const HOUSE_NUMBER_MAX_LENGTH = 5;

    public const FLAT_NUMBER_MAX_LENGTH = 5;

    public const CITY_MAX_LENGTH = 35;

    /** PDF limit; the Polish format NN-NNN is checked separately. */
    public const POSTCODE_MAX_LENGTH = 10;

    /** PDF v1.14 `cover_address.street`; the sender and recipient street is cut at 35 (see above). */
    public const COVER_STREET_MAX_LENGTH = 40;

    /** PDF v1.14 `cover_address.postcode` (`NN-NNN`, Poland only). */
    public const COVER_POSTCODE_MAX_LENGTH = 6;

    /** Text value of one `additional_fields` entry in bytes; assumed, the PDF gives no length (P13). */
    public const ADDITIONAL_FIELD_VALUE_MAX_BYTES = 64;

    public const EMAIL_MAX_LENGTH = 100;

    /** The service requires at least nine digits once separators are removed. */
    public const PHONE_MIN_DIGITS = 9;

    /** PDF field length; a phone number never has more digits (E.164). */
    public const PHONE_MAX_DIGITS = 15;

    /** Hard limit of the service column; the PDF states 10 (open question Q12). */
    public const POINT_ID_MAX_LENGTH = 30;

    /** Point ids longer than this exceed the PDF limit and get a warning. */
    public const POINT_ID_DOCUMENTED_LENGTH = 10;

    public const PARCEL_MAX_AMOUNT = 99;

    /**
     * Most `packs[]` entries one order may carry (ADR-0014 W5-D3). Neither the API documentation nor the SDK states a
     * limit and the per-carrier multi-parcel rules are unknown (api-contracts.md Q33), so this is a conservative
     * plugin limit until Polkurier answers; a draft over it is not sendable.
     */
    public const PARCEL_MAX_ROWS = 10;

    private function __construct()
    {
    }
}
