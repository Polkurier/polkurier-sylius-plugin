<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * How a pickup point lookup ended when the directory answered (failures to answer are exceptions).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
enum PickupPointLookupOutcome: string
{
    /** The directory confirmed the point; the result carries its snapshot. */
    case Found = 'found';

    /** The directory knows no such point of that provider. */
    case NotFound = 'not_found';

    /** The request or the answer failed the adapter's checks; nothing about the point can be trusted. */
    case Rejected = 'rejected';
}
