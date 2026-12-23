<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\PickupPoint;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Psr\Log\LoggerInterface;

/**
 * Hands out the map token of a channel's active account for a points map opened in the admin (ADR-0012 P3, ADR-0037).
 *
 * Application layer core shared by the recipient point card of a shipment draft (OpenRecipientPointMap) and the
 * drop-off point card of a sender (SenderPointComponent). The caller decides the map provider and the country; this
 * class reads the channel's active profile and asks the admin instance of MapTokens (`polkurier_sylius.map_tokens.admin`)
 * for the token: the token cached for the checkout is reused, a new one is issued at most every few hours, and the
 * pause after a failure is shared with the checkout. Never throws for API or configuration failures; logs channel,
 * environment, provider, outcome and correlation id, never the token.
 *
 * @internal
 */
final class OpenAdminPointsMap
{
    public function __construct(
        private readonly ApiProfileProvider $profiles,
        private readonly MapTokens $mapTokens,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Opens the map of one provider for the channel's active account.
     *
     * @param string      $channelCode channel whose active profile issues the token
     * @param string|null $provider    map widget provider; null means the point has no known provider, nothing is asked
     * @param string|null $countryCode country to centre the map on; blank means none
     * @param string      $subject     what the point is for ("recipient", "sender"), used only in the log message
     *
     * @return PointsMapOpening Ready with the token, provider, country and environment; otherwise why not
     */
    public function open(string $channelCode, ?string $provider, ?string $countryCode, string $subject): PointsMapOpening
    {
        if (null === $provider) {
            return $this->finish(new PointsMapOpening(PointsMapOutcome::NotPointService, CorrelationId::generate()), $subject, $channelCode, null, null);
        }

        $environment = null;

        try {
            $environment = $this->profiles->getActiveEnvironment($channelCode);
            $profile = $this->profiles->getProfile($channelCode, $environment);
        } catch (ConfigurationException $failure) {
            return $this->finish(new PointsMapOpening(PointsMapOutcome::NotConfigured, $failure->getCorrelationId()), $subject, $channelCode, $provider, $environment);
        }

        try {
            $token = $this->mapTokens->issue($profile);
        } catch (CheckoutCallRefusedException) {
            return $this->finish(new PointsMapOpening(PointsMapOutcome::CoolingDown, CorrelationId::generate()), $subject, $channelCode, $provider, $environment);
        } catch (PolkurierApiException $failure) {
            return $this->finish(
                new PointsMapOpening(PointsMapOutcome::Failed, $failure->getCorrelationId(), errorCategory: $failure->getCategory()),
                $subject,
                $channelCode,
                $provider,
                $environment,
            );
        }

        $country = trim($countryCode ?? '');

        return $this->finish(
            new PointsMapOpening(
                PointsMapOutcome::Ready,
                CorrelationId::generate(),
                $token,
                $provider,
                '' === $country ? null : strtoupper($country),
                $profile->getEnvironment(),
            ),
            $subject,
            $channelCode,
            $provider,
            $environment,
        );
    }

    private function finish(PointsMapOpening $opening, string $subject, string $channelCode, ?string $provider, ?ApiEnvironment $environment): PointsMapOpening
    {
        $context = [
            'channel' => $channelCode,
            'environment' => $environment?->value,
            'provider' => $provider,
            'outcome' => $opening->outcome->value,
            'category' => $opening->errorCategory?->value,
            'correlation_id' => $opening->correlationId,
        ];
        if (PointsMapOutcome::Ready === $opening->outcome || PointsMapOutcome::NotPointService === $opening->outcome) {
            $this->logger->info(sprintf('Polkurier %s point map answered.', $subject), $context);
        } else {
            $this->logger->warning(sprintf('Polkurier %s point map could not open.', $subject), $context);
        }

        return $opening;
    }
}
