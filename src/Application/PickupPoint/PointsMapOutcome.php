<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\PickupPoint;

/**
 * How the admin's request to open the points map ended (ADR-0012 P3, ADR-0037).
 *
 * @internal
 */
enum PointsMapOutcome: string
{
    /** A map token was handed out; the browser may start the widget. */
    case Ready = 'ready';

    /** No known map provider for the point (service without a point, network the map cannot show); nothing was asked. */
    case NotPointService = 'not_point_service';

    /** The channel's active profile is missing or unreadable; nothing was asked. */
    case NotConfigured = 'not_configured';

    /** The account is pausing after a failed token issue; nothing was asked. */
    case CoolingDown = 'cooling_down';

    /** The token issue failed (transport, API error); the account pauses before the next try. */
    case Failed = 'failed';
}
