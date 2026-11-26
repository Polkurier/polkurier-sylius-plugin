<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

/**
 * The fetched carrier list could not be written to the snapshot pool.
 *
 * The API call itself succeeded; the previous snapshot, if any, is still in place.
 *
 * @internal
 */
final class CarrierCatalogStorageException extends \RuntimeException
{
    public static function saveFailed(): self
    {
        return new self('The carrier list could not be stored in the cache pool.');
    }
}
