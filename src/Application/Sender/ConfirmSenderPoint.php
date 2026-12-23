<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Sender;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\PickupPointDirectory;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupOutcome;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Psr\Log\LoggerInterface;

/**
 * Confirms a channel sender's drop-off point with `get_courier_point` (ADR-0011 P10, decision 3).
 *
 * Application layer use case behind the admin "Confirm point" POST action: asks the PickupPointDirectory
 * wired on the admin executor (not the checkout one, and outside the shop budget) with the channel's
 * active profile. Persisting the confirmation is the caller's job. Never throws for API or configuration
 * failures; logs channel, environment, provider, outcome and correlation id, never the point id.
 *
 * @internal
 */
final class ConfirmSenderPoint
{
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly PickupPointDirectory $directory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Asks the directory whether the point exists and accepts parcels from senders.
     *
     * A provider that no service takes as a sender point (PointServiceRegistry::SENDER_SERVICES) is
     * rejected without a call. API and configuration failures are a confirmation without an outcome,
     * carrying the error category and the correlation id; nothing is thrown.
     *
     * @param string $channelCode channel of the sender, whose active profile is asked
     * @param string $provider    provider of the point, one of PointServiceRegistry::senderProviders()
     * @param string $pointId     point id as stored on the sender
     */
    public function __invoke(string $channelCode, string $provider, string $pointId): SenderPointConfirmation
    {
        if (!\in_array($provider, PointServiceRegistry::SENDER_SERVICES, true)) {
            $confirmation = new SenderPointConfirmation(PickupPointLookupOutcome::Rejected, null, false, CorrelationId::generate());
            // The provider came from the request and is not one we know: it is not logged.
            $this->log($confirmation, $channelCode, null, null);

            return $confirmation;
        }

        $environment = null;

        try {
            $environment = $this->profileProvider->getActiveEnvironment($channelCode);
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
            $result = $this->directory->findPoint($profile, $provider, $pointId);
        } catch (PolkurierApiException $exception) {
            $confirmation = new SenderPointConfirmation(null, null, false, $exception->getCorrelationId(), $exception->getCategory());
            $this->log($confirmation, $channelCode, $provider, $environment);

            return $confirmation;
        }

        $confirmation = new SenderPointConfirmation(
            $result->outcome,
            PickupPointLookupOutcome::Found === $result->outcome ? $result->point?->getDisplayName() : null,
            $result->simulated,
            CorrelationId::generate(),
            environment: $environment,
            acceptsParcels: PickupPointLookupOutcome::Found === $result->outcome && $result->acceptsParcels,
        );
        $this->log($confirmation, $channelCode, $provider, $environment);

        return $confirmation;
    }

    private function log(SenderPointConfirmation $confirmation, string $channelCode, ?string $provider, ?ApiEnvironment $environment): void
    {
        $context = [
            'channel' => $channelCode,
            'environment' => $environment?->value,
            'provider' => $provider,
            'outcome' => $confirmation->outcome?->value,
            'category' => $confirmation->errorCategory?->value,
            'simulated' => $confirmation->simulated,
            'accepts_parcels' => $confirmation->acceptsParcels,
            'correlation_id' => $confirmation->correlationId,
        ];
        if (null === $confirmation->errorCategory) {
            $this->logger->info('Polkurier sender point confirmation answered.', $context);
        } else {
            $this->logger->warning('Polkurier sender point confirmation failed.', $context);
        }
    }
}
