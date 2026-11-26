<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * How a channel insures shipments by default when the admin did not set the declared value in the
 * draft (ADR-0011, slice P9).
 *
 * The admin's draft override always wins; this mode only fills the declared value (`insurance`) of a
 * draft that does not override it.
 *
 * @internal
 */
enum InsuranceDefaultMode: string
{
    /** No insurance unless the admin enters it in the draft (the built-in default). */
    case None = 'none';

    /** Insure for the order total (with shipping, as the cash on delivery amount); PLN orders only. */
    case OrderTotal = 'order_total';

    /** Insure for a fixed amount in grosze stored with the channel defaults. */
    case Fixed = 'fixed';
}
