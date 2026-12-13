<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Normalisations shared by the local validator and the mapper that writes the API request.
 *
 * Both must agree on what a phone number, a Polish postcode or a description becomes on the wire,
 * otherwise a draft that passed validation could still be rewritten or refused by the service.
 *
 * @internal
 */
final class WireFormat
{
    /**
     * Digits of a phone number in the form the plugin sends.
     *
     * Separators and a leading `+` are dropped. For Poland the international prefix 48 or 0048 is
     * removed, leaving exactly nine digits; the service would otherwise keep only the last nine on its
     * own. Foreign numbers keep all digits, including the country prefix.
     *
     * @param string $phone       phone number as entered by the customer or the merchant
     * @param string $countryCode ISO 3166-1 alpha-2 country of the address the phone belongs to
     *
     * @return string|null the digits to send, or null when the number cannot be valid
     */
    public static function phoneDigits(string $phone, string $countryCode): ?string
    {
        if (1 === preg_match('/[^0-9+\s().\/-]/', $phone)) {
            return null;
        }

        $digits = (string) preg_replace('/\D+/', '', $phone);
        if ('PL' === $countryCode) {
            if (13 === strlen($digits) && str_starts_with($digits, '0048')) {
                $digits = substr($digits, 4);
            } elseif (11 === strlen($digits) && str_starts_with($digits, '48')) {
                $digits = substr($digits, 2);
            }

            return 1 === preg_match('/^\d{9}\z/', $digits) ? $digits : null;
        }

        $length = strlen($digits);

        return $length >= WireLimits::PHONE_MIN_DIGITS && $length <= WireLimits::PHONE_MAX_DIGITS ? $digits : null;
    }

    /**
     * Whether the phone number is a Polish mobile number, as the recipient SMS notification requires.
     *
     * The service parses the sent number with libphonenumber (default region PL) and accepts it only
     * when it is valid for PL and of type MOBILE (RecipientSmsNotificationServiceValidator.php:41-62).
     * The check runs on the digits the plugin actually sends (see phoneDigits()), and the pattern is
     * libphonenumber's PL mobile metadata. Status: assumed, the library is not part of this project, so
     * the pattern is a copy of its ranges and may lag behind a numbering plan change. The recipient's
     * country is not considered, the service looks only at the number.
     *
     * @param string $phone       phone number as entered by the customer or the merchant
     * @param string $countryCode ISO 3166-1 alpha-2 country of the address the phone belongs to
     */
    public static function isPolishMobile(string $phone, string $countryCode): bool
    {
        $digits = self::phoneDigits($phone, $countryCode);

        return null !== $digits && 1 === preg_match('/^(?:45|5[0137]|6[069]|7[2389]|88)\d{7}\z/', $digits);
    }

    /**
     * Polish postcode in the `NN-NNN` form, accepting `NNNNN` and surrounding spaces.
     *
     * @return string|null the formatted postcode, or null when the value is not a Polish postcode
     */
    public static function polishPostcode(string $postcode): ?string
    {
        if (1 !== preg_match('/^\s*(\d{2})\s*-?\s*(\d{3})\s*\z/', $postcode, $matches)) {
            return null;
        }

        return $matches[1] . '-' . $matches[2];
    }

    /**
     * Description cut to the wire limit in UTF-8 bytes, never in the middle of a character.
     *
     * The service would cut it silently (`docs/api-contracts.md` 6.5); cutting here lets the admin
     * see the text that is actually sent. Whitespace is collapsed and trimmed first.
     */
    public static function fitDescription(string $description): string
    {
        $description = trim((string) preg_replace('/\s+/u', ' ', $description));
        if (strlen($description) <= WireLimits::DESCRIPTION_MAX_BYTES) {
            return $description;
        }

        return rtrim(mb_strcut($description, 0, WireLimits::DESCRIPTION_MAX_BYTES, 'UTF-8'));
    }

    /**
     * Name of an account as the Polkurier account book keeps it: trimmed and cut to the book's limit in characters.
     *
     * The service cuts a longer name silently (varchar(10), `docs/api-contracts.md` 7a); cutting here lets the admin
     * see the name that is actually saved. A trailing space left by the cut is removed.
     */
    public static function fitBankAccountName(string $name): string
    {
        return rtrim(mb_substr(trim($name), 0, WireLimits::BANK_ACCOUNT_BOOK_NAME_MAX_LENGTH, 'UTF-8'));
    }

    /**
     * Polish bank account for the cash on delivery payout, as 26 digits (NRB).
     *
     * Accepts the national number or the `PL` IBAN, with spaces or hyphens, and verifies the IBAN
     * check digits (ISO 13616 mod 97). The SDK accepts only Polish accounts for `codbankaccount`.
     *
     * @return string|null the 26 digits, or null when the value is not a valid Polish account
     */
    public static function polishBankAccount(string $account): ?string
    {
        $normalised = strtoupper((string) preg_replace('/[\s-]+/', '', $account));
        if (str_starts_with($normalised, 'PL')) {
            $normalised = substr($normalised, 2);
        }
        if (1 !== preg_match('/^\d{26}\z/', $normalised)) {
            return null;
        }

        // Move the country code and check digits to the end; P = 25, L = 21.
        $rearranged = substr($normalised, 2) . '2521' . substr($normalised, 0, 2);
        $remainder = 0;
        foreach (str_split($rearranged, 7) as $chunk) {
            $remainder = (int) ($remainder . $chunk) % 97;
        }

        return 1 === $remainder ? $normalised : null;
    }

    private function __construct()
    {
    }
}
