<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * Whether a carrier needs a pickup point on one side of the shipment, as reported by the
 * `points_map` part of `available_carriers`.
 *
 * `Unknown` is a first-class value: the field is not verified against production and the SDK reads a
 * missing value as empty, so "the API did not say" must never be presented as "no point needed".
 *
 * @internal
 */
enum PointRequirement: string
{
    case None = 'none';
    case Optional = 'optional';
    case Required = 'required';
    case Unknown = 'unknown';
}
