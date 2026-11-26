<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * One stored API token ciphertext with the channel and environment it belongs to, as returned by StoredTokenStore.
 *
 * Used by the key rotation and the token readability check only. The ciphertext is never printed or logged: callers
 * report the channel code and the environment, never the value.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final readonly class StoredToken
{
    /**
     * @param int            $settingsId  Polkurier channel settings id (row of the token)
     * @param string         $channelCode Sylius channel code
     * @param ApiEnvironment $environment profile the token belongs to
     * @param string         $cipherText  TokenCipher output as stored; never a plain token
     */
    public function __construct(
        public int $settingsId,
        public string $channelCode,
        public ApiEnvironment $environment,
        #[\SensitiveParameter]
        public string $cipherText,
    ) {
    }
}
