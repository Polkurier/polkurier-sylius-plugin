<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18 decorator that counts requests handed to the HTTP client.
 *
 * Whether a failed call reached the network decides if a mutating operation may have been applied.
 * Counting at the client boundary proves it directly instead of guessing from SDK exception types.
 * The count is incremented before sending, so a request that failed mid-flight still counts.
 *
 * @internal
 */
final class DispatchCountingClient implements ClientInterface
{
    private int $dispatched = 0;

    public function __construct(
        private readonly ClientInterface $inner,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        ++$this->dispatched;

        return $this->inner->sendRequest($request);
    }

    /** Number of requests dispatched through this client so far. */
    public function getDispatchCount(): int
    {
        return $this->dispatched;
    }
}
