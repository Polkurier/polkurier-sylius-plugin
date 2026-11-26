<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Origin of the cash on delivery of a shipment draft (D6, P7), shown to the admin next to the amount.
 *
 * @internal
 */
enum CodSource: string
{
    /** No cash on delivery: the payment method is not mapped and the admin did not enable it. */
    case None = 'none';

    /** Enabled because the order's payment method is mapped as cash on delivery in the channel. */
    case PaymentMethod = 'payment_method';

    /** Set (enabled, disabled or amount entered) by the admin in the stored draft. */
    case Manual = 'manual';
}
