<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Legacy fingerprint of the order address fields a street correction depended on (ADR-0011 D2, P6).
 *
 * Street corrections stored before ADR-0014 W3 carry this fingerprint: street, postcode, city and country, with
 * whitespace and letter case normalized. New recipient overrides carry RecipientFingerprint, which covers every
 * recipient field; RecipientFingerprint::matches() still accepts this one for a street-only override, so such a
 * correction stays valid while the order address is unchanged (W3-D2).
 *
 * @internal
 */
final class AddressFingerprint
{
    /** Cannot appear in address text, so fields cannot shift into each other. */
    private const SEPARATOR = "\x1F";

    /**
     * @param DraftSource $source order address as read from Sylius
     *
     * @return string sha256 hex digest of the normalized address
     */
    public static function of(DraftSource $source): string
    {
        $parts = [
            self::normalize($source->street),
            self::normalize($source->postcode),
            self::normalize($source->city),
            strtoupper(self::normalize($source->countryCode)),
        ];

        return hash('sha256', implode(self::SEPARATOR, $parts));
    }

    private static function normalize(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }
}
