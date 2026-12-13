<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\UpdateCheck;

/**
 * Thrown by a PluginReleaseSource that could not read the published versions: network failure, timeout, non-200
 * status, oversized or malformed answer. Its message names the kind of failure only, never response content.
 *
 * @internal
 */
final class ReleaseSourceUnavailable extends \RuntimeException
{
}
