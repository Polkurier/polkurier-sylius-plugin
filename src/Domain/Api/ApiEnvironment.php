<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Api;

/**
 * Polkurier account environment a channel talks to.
 *
 * Every channel keeps a separate profile (URL and credentials) per environment and the shop
 * explicitly chooses the active one; the plugin never falls back from one environment to the
 * other. The environment is recorded on each shipment so later calls (label, status, cancel)
 * reach the account that created it.
 *
 * @internal
 */
enum ApiEnvironment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';
}
