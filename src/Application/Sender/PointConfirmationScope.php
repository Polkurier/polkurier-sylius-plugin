<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Sender;

use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Where a sender's drop-off point confirmation is valid: the transport and the API environment it was
 * checked in, e.g. `http:production` (ADR-0011 P10).
 *
 * Application layer helper shared by the "confirm point" admin action, which stores the scope with the
 * confirmation, and the shipping configuration adapter, which treats a confirmation from another scope
 * as unconfirmed. So a point confirmed by the mock transport or in the sandbox is checked again after
 * switching to the real API or to production.
 *
 * @internal
 */
final class PointConfirmationScope
{
    /**
     * @param ApiProfileProvider $profiles  source of the channel's active environment
     * @param string             $transport configured transport (`mock` or `http`)
     */
    public function __construct(
        private readonly ApiProfileProvider $profiles,
        private readonly string $transport,
    ) {
    }

    /**
     * Scope of a confirmation made now in the given environment.
     */
    public function of(ApiEnvironment $environment): string
    {
        return $this->transport . ':' . $environment->value;
    }

    /**
     * Scope a confirmation must have to count for the channel now; null when the channel has no
     * Polkurier configuration, so no confirmation counts.
     */
    public function current(string $channelCode): ?string
    {
        try {
            return $this->of($this->profiles->getActiveEnvironment($channelCode));
        } catch (ConfigurationException) {
            return null;
        }
    }
}
