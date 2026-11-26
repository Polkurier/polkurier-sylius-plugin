<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;

/**
 * Why the last status check of a created order failed (R8, ADR-0016), stored in `status_error`.
 *
 * The API error categories are mirrored so a failed `get_orders` keeps its safe taxonomy; three more cases
 * describe a read that worked but could not be used: no row for the order's external_* pair, a row of another
 * order number, or a recorded profile that no longer matches the channel. Only these codes reach the database
 * and the admin page, never an API text.
 *
 * @internal
 */
enum StatusCheckFailure: string
{
    case Authentication = 'authentication';
    case Validation = 'validation';
    case RateLimited = 'rate_limited';
    case Unavailable = 'unavailable';
    case Business = 'business';
    case Unknown = 'unknown';
    case Transport = 'transport';
    case Configuration = 'configuration';

    /** `get_orders` returned no row for the order's external_* pair. */
    case NotFound = 'not_found';

    /** The row found carries another order number than the one recorded at creation. */
    case OrderMismatch = 'order_mismatch';

    /** The environment, host or account recorded with the order does not match the channel's profile any more. */
    case ProfileMismatch = 'profile_mismatch';

    /**
     * The failure for an API error category.
     *
     * @param ApiErrorCategory $category category of the failed `get_orders` call
     *
     * @return self the case with the same value
     */
    public static function fromApiErrorCategory(ApiErrorCategory $category): self
    {
        return self::from($category->value);
    }
}
