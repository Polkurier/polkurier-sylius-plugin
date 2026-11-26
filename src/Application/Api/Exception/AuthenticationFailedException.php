<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;

/**
 * The API rejected the profile credentials (EMPTY_AUTH_DATA, ERROR_AUTH_DATA, TOKEN_IS_NO_ACTIV, ...) or test_auth_api did not confirm them.
 *
 * @internal
 */
final class AuthenticationFailedException extends PolkurierApiException
{
    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Authentication;
    }
}
