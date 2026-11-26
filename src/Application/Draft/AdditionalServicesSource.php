<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Where the additional services (`courierservice`) of a draft come from (ADR-0011 P13 S2).
 *
 * @internal
 */
enum AdditionalServicesSource: string
{
    /** No services: the channel has no defaults and the admin chose none, or explicitly none. */
    case None = 'none';

    /** The channel's default services, inherited by the draft. */
    case Channel = 'channel';

    /** Services the admin chose on the draft, replacing the channel defaults (an empty choice is "none"). */
    case Admin = 'admin';
}
