<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Origin of the declared value (`insurance`) of a shipment draft (slice P9), shown next to the amount.
 *
 * @internal
 */
enum InsuranceSource: string
{
    /** Not insured: no override and the channel default is none (or was skipped with a warning). */
    case None = 'none';

    /** Set by the admin in the stored draft, including an explicit zero (no insurance). */
    case Manual = 'manual';

    /** The channel default: insure for the order total. */
    case ChannelOrderTotal = 'channel_order_total';

    /** The channel default: insure for a fixed amount. */
    case ChannelFixed = 'channel_fixed';
}
