<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http;

/**
 * Thrown from the transfer progress callback to abort a response above the size limit.
 *
 * The HTTP client turns it into a transport error, so it never reaches callers directly.
 *
 * @internal
 */
final class ResponseTooLargeException extends \RuntimeException
{
}
