<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;

/**
 * The API reported maintenance or an internal error (MAINTENANCE_MODE, INTERNAL_SERVER_ERROR); retry later.
 *
 * @internal
 */
final class ServiceUnavailableException extends PolkurierApiException
{
    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Unavailable;
    }
}
