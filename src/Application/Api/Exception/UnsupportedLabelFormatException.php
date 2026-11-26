<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ApiOperation;

/**
 * `get_label` answered with a file that is not a PDF (R7, ADR-0015 Q2).
 *
 * The service sends the label in the format set for the carrier on the Polkurier account (PDF, Zebra/ZPL, GIF for
 * UPS) and the plugin accepts PDF only, so the administrator has to switch the carrier to PDF in the Polkurier panel.
 * Carries only the name of the recognised format (`zpl`, `gif`, `png`, `unknown`), never the bytes.
 *
 * @internal
 */
final class UnsupportedLabelFormatException extends PolkurierApiException
{
    public const FORMAT_ZPL = 'zpl';

    public const FORMAT_GIF = 'gif';

    public const FORMAT_PNG = 'png';

    public const FORMAT_UNKNOWN = 'unknown';

    /**
     * @param string $correlationId id shared with the log record of the call
     * @param string $format        recognised format, one of the FORMAT_* constants
     */
    public function __construct(string $correlationId, private readonly string $format)
    {
        parent::__construct(ApiOperation::GetLabel, true, $correlationId);
    }

    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Business;
    }

    /** Recognised format of the refused file (one of the FORMAT_* constants). */
    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * Name of the format the bytes start with; anything not recognised is FORMAT_UNKNOWN.
     */
    public static function detect(string $bytes): string
    {
        $head = ltrim(substr($bytes, 0, 64));

        return match (true) {
            str_starts_with($head, '^XA'), str_starts_with($head, '~') => self::FORMAT_ZPL,
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => self::FORMAT_GIF,
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::FORMAT_PNG,
            default => self::FORMAT_UNKNOWN,
        };
    }

    protected function describeDetails(): array
    {
        return ['format ' . $this->format];
    }
}
