<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

/**
 * What went wrong below the API envelope when a call failed in the transport layer.
 *
 * @internal
 */
enum TransportFailureKind: string
{
    /** Connection, TLS or timeout failure reported by the HTTP client. */
    case Network = 'network';

    /** The server answered with an HTTP status other than 200 (the API always answers 200). */
    case UnexpectedHttpStatus = 'unexpected_http_status';

    /** The body is not a readable API envelope (proxy page, truncated or oversized body). */
    case MalformedResponse = 'malformed_response';
}
