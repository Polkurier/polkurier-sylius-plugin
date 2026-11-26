<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Fingerprint of every order recipient field a recipient override depends on (ADR-0014 W3-D1, W3-D2).
 *
 * A stored RecipientOverride carries the fingerprint of the order recipient data it was made for. When the customer
 * or an admin changes any recipient field of the order (first or last name, company, street, postcode, city,
 * country, phone or e-mail), the fingerprint changes and PrepareShipmentDraft drops the whole override with a
 * warning instead of sending the admin's edit for a different recipient. Whitespace and letter case are normalized
 * like in AddressFingerprint, so cosmetic edits of the order do not invalidate an override.
 *
 * The format is `r2:<sha256 hex>` (67 characters), which tells it apart from the bare 64-hex AddressFingerprint
 * that street corrections stored before W3 carry: matches() still accepts such a legacy fingerprint, but only for
 * an override of the street alone, which is all it ever covered.
 *
 * Application layer, pure: used by SaveShipmentDraft (creation), PrepareShipmentDraft (verification) and the
 * DraftFormBasis of the admin form (G1). The digest carries no personal data in readable form.
 *
 * @internal
 */
final class RecipientFingerprint
{
    /** Prefix and version of the fingerprint format. */
    public const PREFIX = 'r2:';

    /** Cannot appear in recipient text, so fields cannot shift into each other. */
    private const SEPARATOR = "\x1F";

    /**
     * @param DraftSource $source order recipient data as read from Sylius
     *
     * @return string `r2:` followed by the sha256 hex digest of the normalized recipient fields
     */
    public static function of(DraftSource $source): string
    {
        $parts = [
            self::normalize($source->firstName),
            self::normalize($source->lastName),
            self::normalize($source->company),
            self::normalize($source->street),
            self::normalize($source->postcode),
            self::normalize($source->city),
            strtoupper(self::normalize($source->countryCode)),
            self::normalize($source->phone),
            self::normalize($source->email),
        ];

        return self::PREFIX . hash('sha256', implode(self::SEPARATOR, $parts));
    }

    /**
     * Whether a stored override still belongs to the current order recipient data.
     *
     * @param string            $stored   fingerprint stored with the override, untrusted
     * @param DraftSource       $source   current order data
     * @param RecipientOverride $override the stored override; its shape decides whether a legacy fingerprint counts
     *
     * @return bool true for an `r2:` fingerprint equal to of(); for a legacy 64-hex AddressFingerprint only when the
     *              override changes the street alone and the order address still has that fingerprint (W3-D2);
     *              false for anything else
     */
    public static function matches(string $stored, DraftSource $source, RecipientOverride $override): bool
    {
        if (str_starts_with($stored, self::PREFIX)) {
            return hash_equals(self::of($source), $stored);
        }
        if (1 === preg_match('/^[0-9a-f]{64}$/D', $stored)) {
            return $override->isStreetOnly() && hash_equals(AddressFingerprint::of($source), $stored);
        }

        return false;
    }

    private static function normalize(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    private function __construct()
    {
    }
}
