<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\AutoShip;

/**
 * What the automatic "ship" did for one Sylius shipment (ADR-0034), logged and counted by ApplyShipRule.
 *
 * @internal
 */
enum AutoShipOutcome: string
{
    /** The shipment was marked as shipped. */
    case Shipped = 'shipped';

    /** The channel's rule does not apply to the shipment now (rule off, wrong status, too old, simulated, already shipped). */
    case NotDue = 'not_due';

    /** Sylius refused the transition: the shipment or its order was changed meanwhile, e.g. shipped or cancelled by hand. */
    case Refused = 'refused';

    /** Another operation holds the shipment lock; a later run retries. */
    case Busy = 'busy';

    /** The transition or a listener of the shop failed; nothing was shipped, a later run retries. */
    case Failed = 'failed';
}
