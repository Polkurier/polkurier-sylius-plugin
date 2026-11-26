<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * One shipping method mapping whose channel lacks a complete API profile, as returned by CredentialGaps.
 *
 * Carries identifiers and display names only, never the stored URL, login or token, so it is safe to render.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final readonly class CredentialGap
{
    /**
     * @param int                 $mappingId        Polkurier shipping method mapping id
     * @param int                 $shippingMethodId Sylius shipping method id
     * @param string              $channelCode      Sylius channel code
     * @param string              $channelName      channel name, the code when the channel has no name
     * @param int|null            $settingsId       Polkurier channel settings id; null when the channel has no settings
     * @param ApiEnvironment|null $environment      active environment of the channel; null without settings
     */
    public function __construct(
        public int $mappingId,
        public int $shippingMethodId,
        public string $channelCode,
        public string $channelName,
        public ?int $settingsId,
        public ?ApiEnvironment $environment,
    ) {
    }
}
