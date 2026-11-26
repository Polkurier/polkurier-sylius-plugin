<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard;

/**
 * What happened to a call after the guard admitted it.
 *
 * @internal
 */
enum GuardOutcome
{
    /** Nothing was dispatched (e.g. the SDK rejected the payload before sending). */
    case NotSent;

    /** The API answered with something other than a rate-limit refusal. */
    case Responded;

    /** The API refused the call because of the request limit. */
    case RateLimited;

    /** The request was dispatched but no usable answer came back (timeout, network, bad body). */
    case NoResponse;
}
