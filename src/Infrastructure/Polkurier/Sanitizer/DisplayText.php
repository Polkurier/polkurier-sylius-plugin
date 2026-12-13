<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer;

use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;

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
    /** Longest raw API text looked at by plainText(); the rest is cut before any pattern runs. */
    public const PLAIN_TEXT_INPUT_BYTES = 4096;

    /** Default length of a plainText() result (ADR-0029). */
    public const PLAIN_TEXT_MAX_LENGTH = 300;

    /** A run of 16 or more digits, optionally grouped by single spaces or hyphens: a bank account, never an address. */
    private const LONG_DIGIT_RUN = '/\d(?:[ -]?\d){15,}/';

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

    /**
     * Reduces an API message that may carry markup to one bounded, printable line.
     *
     * The input is cut to PLAIN_TEXT_INPUT_BYTES first (on a character boundary), then script and style bodies are
     * removed (code, not an explanation), tags are stripped, entities decoded, runs of 16 or more digits are masked
     * like a bank account (ADR-0021 D2, BankAccountMask) and the rest goes through singleLine().
     *
     * @param string $value     raw text from the API
     * @param int    $maxLength maximum length in characters of the result
     *
     * @return string|null the cleaned text, or null when nothing printable is left
     */
    public static function plainText(string $value, int $maxLength = self::PLAIN_TEXT_MAX_LENGTH): ?string
    {
        $value = mb_scrub(mb_strcut($value, 0, self::PLAIN_TEXT_INPUT_BYTES, 'UTF-8'), 'UTF-8');
        $value = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#isu', ' ', $value);
        $value = html_entity_decode(strip_tags($value), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $value = (string) preg_replace_callback(
            self::LONG_DIGIT_RUN,
            static fn (array $run): string => BankAccountMask::mask($run[0]),
            $value,
        );

        return self::singleLine($value, $maxLength);
    }

    /**
     * Cleans a multi-line text that is shown verbatim, such as the account holder statement.
     *
     * Line breaks are kept (CRLF, CR and the Unicode line and paragraph separators become "\n"), tabs become a space,
     * other control characters and format characters (bidi overrides, zero-width) are removed, invalid UTF-8 is
     * scrubbed. The text is never shortened: a legal statement cut in the middle would be misleading, so a result
     * longer than the limit is refused.
     *
     * @param string $value     raw text from the API
     * @param int    $maxLength maximum length in characters of the cleaned text
     *
     * @return string|null the cleaned text, or null when nothing printable is left or the text exceeds the limit
     */
    public static function multiLine(string $value, int $maxLength): ?string
    {
        // A character takes at most four bytes and cleaning only removes or swaps characters: a longer input cannot fit.
        if (\strlen($value) > $maxLength * 4) {
            return null;
        }

        $value = mb_scrub($value, 'UTF-8');
        $value = (string) preg_replace('/\p{Cf}+/u', '', $value);
        $value = (string) preg_replace('/\r\n|[\r\p{Zl}\p{Zp}]/u', "\n", $value);
        $value = (string) preg_replace('/\t/u', ' ', $value);
        $value = trim((string) preg_replace('/[^\P{Cc}\n]/u', '', $value));

        if ('' === $value || mb_strlen($value) > $maxLength) {
            return null;
        }

        return $value;
    }
}
