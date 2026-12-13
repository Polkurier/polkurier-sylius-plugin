<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

/**
 * Transport of the plugin (`polkurier_sylius.transport`): `mock` answers locally and marks its results as
 * simulated, `http` talks to the real Polkurier API.
 *
 * The single source of the two wire values. They also end up in stored data — cache keys, the sender point
 * confirmation scope and the create confirmation target hash — so the values must never change.
 *
 * @internal
 */
enum ApiTransport: string
{
    case Mock = 'mock';
    case Http = 'http';

    /**
     * Whether the given configured transport value is the simulated one.
     *
     * @param string $transport value of the `polkurier_sylius.transport` parameter
     */
    public static function isSimulated(string $transport): bool
    {
        return self::Mock->value === $transport;
    }
}
