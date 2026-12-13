<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer;

use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * Lets through only values of a known, harmless shape from Polkurier responses.
 *
 * API error texts, response bodies and validation messages may contain recipient names,
 * addresses or phone numbers, so nothing free-form ever leaves the transport adapter. What may
 * pass is restricted by shape (an allowlist), not by trying to detect personal data: symbolic
 * error codes, small integers, field paths and a numeric Retry-After. Anything else becomes null.
 *
 * @internal
 */
final class WireValueSanitizer
{
    private const ERROR_CODE_PATTERN = '/^[A-Z][A-Z0-9_]{0,63}$/';

    private const FIELD_PATH_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,40}(?:\[\d{1,3}\])?(?:\.[A-Za-z_][A-Za-z0-9_]{0,40}(?:\[\d{1,3}\])?){0,5}$/';

    private const MAX_FIELD_PATHS = 20;

    private const MAX_STATUS_CODE = 999999;

    private const MAX_RETRY_AFTER_SECONDS = 3600;

    /** 26 digits (Polish NRB, optionally with `PL`) or an IBAN: two letters, two check digits, 10-30 characters. */
    private const BANK_ACCOUNT_PATTERN = '/^(?:(?:PL)?\d{26}|[A-Z]{2}\d{2}[A-Z0-9]{10,30})\z/';

    private const MAX_BANK_ACCOUNT_LENGTH = 64;

    private const MAX_BANK_ACCOUNTS = 10;

    public function __construct(private readonly ClockInterface $clock = new NativeClock())
    {
    }

    /** Symbolic API error code such as "VALIDATION_ERROR", or null for anything else. */
    public function errorCode(?string $value): ?string
    {
        return null !== $value && 1 === preg_match(self::ERROR_CODE_PATTERN, $value) ? $value : null;
    }

    /** Numeric API status code within a sane range, or null. */
    public function statusCode(?int $value): ?int
    {
        return null !== $value && $value >= 0 && $value <= self::MAX_STATUS_CODE ? $value : null;
    }

    /**
     * Wire field paths such as "recipient.postcode" or "packs[1].weight"; other entries are
     * dropped, duplicates removed and the list capped.
     *
     * @param iterable<mixed> $paths
     *
     * @return list<string>
     */
    public function fieldPaths(iterable $paths): array
    {
        $accepted = [];
        foreach ($paths as $path) {
            if (is_string($path) && 1 === preg_match(self::FIELD_PATH_PATTERN, $path)) {
                $accepted[$path] = true;
            }
            if (count($accepted) >= self::MAX_FIELD_PATHS) {
                break;
            }
        }

        return array_keys($accepted);
    }

    /**
     * Masked form of the bank accounts an API refusal names (`unverified_bank_accounts`, API 1.18.0).
     *
     * The API lists canonical keys: 26 digits for a Polish account, an IBAN with its country code for a foreign
     * one. Only values of that shape pass (spaces, hyphens and a `PL` prefix tolerated); they are deduplicated by
     * their digits, capped and returned masked, so a full account number never leaves the transport adapter.
     *
     * @param mixed $accounts the raw value of the response field
     *
     * @return list<string> masks such as `•••• 1234`
     */
    public function bankAccountMasks(mixed $accounts): array
    {
        if (!is_array($accounts)) {
            return [];
        }

        $masks = [];
        foreach ($accounts as $account) {
            if (!is_string($account) || strlen($account) > self::MAX_BANK_ACCOUNT_LENGTH) {
                continue;
            }
            $normalised = strtoupper((string) preg_replace('/[\s-]+/', '', $account));
            if (1 !== preg_match(self::BANK_ACCOUNT_PATTERN, $normalised)) {
                continue;
            }
            $masks[(string) preg_replace('/\D+/', '', $normalised)] = BankAccountMask::mask($normalised);
            if (count($masks) >= self::MAX_BANK_ACCOUNTS) {
                break;
            }
        }

        return array_values($masks);
    }

    /**
     * Retry-After as a wait in seconds, capped; accepts delta-seconds and the HTTP-date form (a date
     * that is not in the future is ignored). Garbage is ignored.
     */
    public function retryAfterSeconds(?string $header): ?int
    {
        if (null === $header) {
            return null;
        }
        if (1 === preg_match('/^\s*(\d{1,6})\s*$/', $header, $match)) {
            return min((int) $match[1], self::MAX_RETRY_AFTER_SECONDS);
        }

        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', trim($header), new \DateTimeZone('UTC'));
        if (false === $date || strlen($header) > 40) {
            return null;
        }

        $wait = $date->getTimestamp() - $this->clock->now()->getTimestamp();

        return $wait > 0 ? min($wait, self::MAX_RETRY_AFTER_SECONDS) : null;
    }
}
