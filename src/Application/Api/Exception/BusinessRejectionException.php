<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;

/**
 * The API refused the request for a business reason and sent no error code (no funds, carrier refusal, order already cancelled, ...). The API text is dropped because it may contain personal data.
 *
 * @internal
 */
final class BusinessRejectionException extends PolkurierApiException
{
    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Business;
    }
}
