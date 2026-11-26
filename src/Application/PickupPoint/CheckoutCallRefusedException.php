<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\PickupPoint;

/**
 * A checkout call to Polkurier was not made, because the shop's (or the account's) API budget is used
 * up, the client reached its own limit of API-bound calls or the map token is in its pause after a
 * failure (ADR-0009, decisions 8 and 14). Nothing was sent; the customer may try again later.
 *
 * @internal
 */
final class CheckoutCallRefusedException extends \RuntimeException
{
    public const REASON_SHOP_BUDGET = 'shop_budget';

    public const REASON_COOLDOWN = 'cooldown';

    public const REASON_CLIENT_LIMIT = 'client_limit';

    private function __construct(public readonly string $reason)
    {
        parent::__construct(sprintf('Polkurier checkout call refused locally (%s).', $reason));
    }

    public static function shopBudgetExhausted(): self
    {
        return new self(self::REASON_SHOP_BUDGET);
    }

    /** The current client used up its allowance of calls that miss the cache. */
    public static function clientLimitReached(): self
    {
        return new self(self::REASON_CLIENT_LIMIT);
    }

    public static function coolingDown(): self
    {
        return new self(self::REASON_COOLDOWN);
    }
}
