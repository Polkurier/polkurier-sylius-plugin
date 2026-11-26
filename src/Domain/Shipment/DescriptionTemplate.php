<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * The contents description rule of ADR-0011 D12 in one place: a channel template with an order number
 * placeholder, transliterated to ASCII and fitted to the wire byte limit.
 *
 * Used by the shipment draft to render the description (from the channel template or the admin's
 * override) and by the channel shipping defaults form to reject a template that could never fit
 * (slice P9). Pure functions, no state.
 *
 * @internal
 */
final class DescriptionTemplate
{
    /** Built-in template used by a channel without shipping defaults. */
    public const DEFAULT = 'Zamowienie {number}';

    /** Replaced by the Sylius order number. */
    public const PLACEHOLDER = '{number}';

    /** Order number used to check that a template fits: Sylius numbers are nine digits by default. */
    public const SAMPLE_ORDER_NUMBER = '000000000';

    /** Length of the stored template column. */
    public const MAX_TEMPLATE_LENGTH = 64;

    public const VIOLATION_BLANK = 'blank';

    public const VIOLATION_NON_ASCII = 'non_ascii';

    public const VIOLATION_TOO_LONG = 'too_long';

    private const POLISH_TO_ASCII = [
        'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z',
    ];

    private function __construct()
    {
    }

    /** Replaces Polish letters with their ASCII base letters; other characters are kept. */
    public static function transliterate(string $text): string
    {
        return strtr($text, self::POLISH_TO_ASCII);
    }

    /**
     * Wire description of a free text (the admin's override): transliterated, whitespace collapsed and
     * cut to WireLimits::DESCRIPTION_MAX_BYTES without splitting a character.
     */
    public static function fit(string $text): string
    {
        return WireFormat::fitDescription(self::transliterate($text));
    }

    /**
     * Wire description of an order from a template.
     *
     * @param string $template    template with the optional `{number}` placeholder
     * @param string $orderNumber Sylius order number
     */
    public static function render(string $template, string $orderNumber): string
    {
        return self::fit(str_replace(self::PLACEHOLDER, $orderNumber, $template));
    }

    /**
     * Whether render() has to cut the description, so the draft can warn that text was lost.
     */
    public static function isTruncated(string $template, string $orderNumber): bool
    {
        return strlen(self::normalized(str_replace(self::PLACEHOLDER, $orderNumber, $template))) > WireLimits::DESCRIPTION_MAX_BYTES;
    }

    /**
     * Why a channel template cannot be saved, or null when it is valid.
     *
     * @return self::VIOLATION_*|null `blank` (nothing but whitespace), `non_ascii` (a character other
     *                                than a Polish letter outside ASCII) or `too_long` (more than the wire
     *                                limit with a nine-digit order number)
     */
    public static function violation(string $template): ?string
    {
        $normalized = self::normalized($template);
        if ('' === $normalized) {
            return self::VIOLATION_BLANK;
        }
        if (1 === preg_match('/[^\x20-\x7E]/', $normalized)) {
            return self::VIOLATION_NON_ASCII;
        }
        if (self::isTruncated($template, self::SAMPLE_ORDER_NUMBER)) {
            return self::VIOLATION_TOO_LONG;
        }

        return null;
    }

    /** Transliterated text with whitespace runs collapsed and trimmed, as WireFormat sends it. */
    private static function normalized(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::transliterate($text)));
    }
}
