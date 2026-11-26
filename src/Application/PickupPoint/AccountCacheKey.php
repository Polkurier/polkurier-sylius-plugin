<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\PickupPoint;

use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Cache keys of checkout data that belong to one Polkurier account under one transport.
 *
 * The account part is a fingerprint of environment, API URL and login (as for the carrier catalog
 * snapshots, ADR-0008, decision 6), so changed credentials or another transport never see an entry
 * of the previous ones; the login itself never appears in a key.
 *
 * @internal
 */
final class AccountCacheKey
{
    /**
     * @param string       $prefix    PSR-6-safe namespace of the entry, e.g. `polkurier_sylius.map_token.v1`
     * @param string       $transport configured transport (`mock` or `http`)
     * @param list<string> $parts     further key parts, hashed together with the account
     */
    public static function for(string $prefix, string $transport, ApiProfile $profile, array $parts = []): string
    {
        $account = hash('sha256', implode("\0", [$profile->getEnvironment()->value, $profile->getApiUrl(), $profile->getLogin(), ...$parts]));

        return sprintf('%s.%s.%s', $prefix, $transport, $account);
    }

    /**
     * Opaque identifier of the account under the transport, shared by every checkout call made for it
     * (the per-account API budget); contains no login.
     *
     * @param string $transport configured transport (`mock` or `http`)
     */
    public static function scope(string $transport, ApiProfile $profile): string
    {
        return self::for('polkurier_sylius.account.v1', $transport, $profile);
    }
}
