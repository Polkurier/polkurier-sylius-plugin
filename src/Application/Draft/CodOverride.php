<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;

/**
 * Cash on delivery set by the admin in a stored draft, replacing the payment method mapping (D6, P7).
 *
 * Needed when the mapping is wrong for one order, when the order currency is not PLN (the amount
 * must then be entered by hand), when an order with several shipments splits the amount, or when one
 * shipment needs another settlement term or return method than the channel default (`codtype` S,
 * `return_cod` BA when the channel sets none; ADR-0014 W4, W4c). A null field inherits the channel
 * default; SaveShipmentDraft stores a term or a return method only when it differs from the channel
 * default, and no bank account when the effective return method needs none.
 *
 * @internal
 */
final class CodOverride
{
    /**
     * @param bool               $enabled       false = no cash on delivery even if the payment method is mapped
     * @param int|null           $amountMinor   amount in grosze (PLN); null = order total when the order is in PLN
     * @param int|null           $bankAccountId payout account of the order's channel; null = channel default
     * @param CodSettlement|null $settlement    payout term (`codtype`); null = the channel default
     * @param CodReturn|null     $return        return method (`return_cod`); null = the channel default
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly ?int $amountMinor = null,
        public readonly ?int $bankAccountId = null,
        public readonly ?CodSettlement $settlement = null,
        public readonly ?CodReturn $return = null,
    ) {
    }
}
