<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\Webservice\Api\Http\ClientFactoryInterface;
use Psr\Http\Client\ClientInterface;

/**
 * Hands the SDK the client prepared for its profile instead of letting it build a Guzzle client.
 *
 * @internal
 */
final class FixedClientFactory implements ClientFactoryInterface
{
    public function __construct(
        private readonly ClientInterface $client,
    ) {
    }

    public function create(): ClientInterface
    {
        return $this->client;
    }
}
