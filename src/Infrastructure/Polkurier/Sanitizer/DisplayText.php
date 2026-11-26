<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer;

/**
 * Turns free text from a Polkurier response into a short single line safe to store and display.
 *
 * Used for values the plugin shows to people (service names, pickup point names and addresses),
 * which come from an untrusted API: invalid UTF-8 is scrubbed, format characters that could disguise
 * the text (bidi overrides, zero-width) are removed, control characters, line breaks and runs of
 * whitespace collapse to one space, and the result is cut to the caller's limit. HTML is left as
 * text; escaping is the job of the template that renders it.
 *
 * @internal
 */
final class DisplayText
{
    /**
     * @param string $value     raw text from the API
     * @param int    $maxLength maximum length in characters of the result
     *
     * @return string|null the cleaned text, or null when nothing printable is left
     */
    public static function singleLine(string $value, int $maxLength): ?string
    {
        $value = mb_scrub($value, 'UTF-8');
        $value = (string) preg_replace('/\p{Cf}+/u', '', $value);
        $value = (string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $value);
        $value = trim(mb_substr(trim($value), 0, $maxLength));

        return '' === $value ? null : $value;
    }
}
