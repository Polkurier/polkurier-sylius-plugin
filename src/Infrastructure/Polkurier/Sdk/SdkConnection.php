<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\DispatchCountingClient;
use Polkurier\Webservice\PolkurierWebservice;

/**
 * SDK facade bound to one profile, together with the client whose dispatch count tells whether a
 * call reached the network.
 *
 * @internal
 */
final class SdkConnection
{
    public function __construct(
        public readonly PolkurierWebservice $webservice,
        public readonly DispatchCountingClient $client,
    ) {
    }
}
