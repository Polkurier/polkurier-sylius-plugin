<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Read side of the stored connection test results for the admin templates (R9 S8, ADR-0018 D4).
 *
 * Twig runtime behind ConnectionCheckExtension. Serves the soft warning of the channel settings form when the
 * administrator switches to production without a passed production test; it only reads and never blocks saving
 * (ADR-0007, decision 4). Never calls the Polkurier API: it reads ConnectionCheckStore only.
 *
 * @internal
 */
final class ConnectionCheckRuntime implements RuntimeExtensionInterface
{
    public function __construct(private readonly ConnectionCheckStore $store)
    {
    }

    /**
     * Whether a connection test against the real production API passed for the saved production profile.
     *
     * @param string|null $channelCode channel of the settings; null (not chosen yet, nothing saved) counts as unproven
     *
     * @return bool false when there is no current result, the last one failed or only a simulation passed
     */
    public function provesProduction(?string $channelCode): bool
    {
        return null !== $channelCode &&
            true === $this->store->last($channelCode, ApiEnvironment::Production)?->provesCredentials();
    }
}
