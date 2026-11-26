<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Whether the active account's stored carrier list could tell anything about a service (ADR-0011 P8).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
enum CatalogServiceState: string
{
    /** No usable snapshot: never fetched, cleared cache, or no profile for the active environment. */
    case NoSnapshot = 'no_snapshot';

    /** The snapshot exists but does not list the service. */
    case NotOffered = 'not_offered';

    /** The snapshot lists the service. */
    case Offered = 'offered';
}
