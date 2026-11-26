<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

/**
 * Generates the id that ties an API failure shown to the merchant to its log record.
 *
 * Random and short (16 hex characters); it carries no information about the order or customer.
 *
 * @internal
 */
final class CorrelationId
{
    private function __construct()
    {
    }

    public static function generate(): string
    {
        return bin2hex(random_bytes(8));
    }
}
