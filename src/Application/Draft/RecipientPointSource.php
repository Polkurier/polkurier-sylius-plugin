<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Where the recipient pickup point of a draft comes from (ADR-0011 P11).
 *
 * @internal
 */
enum RecipientPointSource: string
{
    /** No point is sent: the service takes none, or no stored point fits the shipment. */
    case None = 'none';

    /** The point the customer chose in the checkout. */
    case Customer = 'customer';

    /** The point the admin confirmed on the draft, replacing the customer's choice. */
    case Admin = 'admin';
}
