<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Where the label address (`cover_address`) of a draft comes from (ADR-0011 P11a).
 *
 * @internal
 */
enum CoverAddressSource: string
{
    /** No label address: the channel has no default and the admin chose none, or explicitly none. */
    case None = 'none';

    /** The channel's default label address template, inherited by the draft. */
    case Channel = 'channel';

    /** A template the admin chose on the draft, replacing the channel default. */
    case Admin = 'admin';
}
