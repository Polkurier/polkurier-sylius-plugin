<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

/**
 * Plugin-level classification of every failure of a Polkurier API call.
 *
 * Callers branch on the category (retry later, fix configuration, show the merchant a message)
 * instead of on SDK exceptions or raw API texts, which may contain personal data. Each category
 * has a translation key for a safe, localized admin message (docs/api-contracts.md, section 4).
 *
 * @internal
 */
enum ApiErrorCategory: string
{
    case Authentication = 'authentication';
    case Validation = 'validation';
    case RateLimited = 'rate_limited';
    case Unavailable = 'unavailable';
    case Business = 'business';
    case Unknown = 'unknown';
    case Transport = 'transport';
    case Configuration = 'configuration';

    /** Translation key (domain "messages") of the merchant-facing message for this category. */
    public function translationKey(): string
    {
        return 'polkurier_sylius.api_error.' . $this->value;
    }
}
