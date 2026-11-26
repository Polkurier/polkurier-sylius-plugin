<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Non-secret summary of the Polkurier settings of one channel, as ChannelSettingsOverview returns it.
 *
 * @internal
 */
final readonly class ChannelSettingsRow
{
    /**
     * @param string         $channelCode           Sylius channel code
     * @param ApiEnvironment $activeEnvironment     environment new shipments are created in
     * @param bool           $activeProfileComplete whether the active profile has API URL, login and token stored
     * @param string|null    $apiHost               host of the active profile's API URL; null when none or not a valid URL
     */
    public function __construct(
        public string $channelCode,
        public ApiEnvironment $activeEnvironment,
        public bool $activeProfileComplete,
        public ?string $apiHost,
    ) {
    }
}
