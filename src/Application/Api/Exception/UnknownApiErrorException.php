<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;

/**
 * The API reported an error the plugin does not recognise (UNKNOWN_ERROR or a code outside the known set). The set of codes is open, so this is an expected category, not a bug.
 *
 * @internal
 */
final class UnknownApiErrorException extends PolkurierApiException
{
    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Unknown;
    }
}
