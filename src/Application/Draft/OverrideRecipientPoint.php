<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\PickupPointDirectory;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupOutcome;
use Polkurier\SyliusPlugin\Application\Port\Result\RecipientPoint;
use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Psr\Log\LoggerInterface;

/**
 * Lets the admin replace the customer's recipient pickup point on a shipment draft (ADR-0011 P11).
 *
 * Application layer use case behind the admin "change point" and "restore customer point" POST actions.
 * The new point is confirmed with `get_courier_point` through the PickupPointDirectory wired on the admin
 * executor (admin timeouts, outside the shop budget), in the network of the draft's service and with the
 * channel's active profile, and stored with the draft only when RecipientPointRule says it fits the
 * shipment. The customer's frozen choice (ADR-0009) is never modified. Never throws for API or
 * configuration failures; logs channel, environment, provider, outcome and correlation id, never the
 * point id.
 *
 * @internal
 */
final class OverrideRecipientPoint
{
    public function __construct(
        private readonly ShipmentDraftStore $store,
        private readonly ApiProfileProvider $profiles,
        private readonly PickupPointDirectory $directory,
        private readonly PointServiceRegistry $pointServices,
        private readonly RecipientPointRule $rule,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Confirms the point and stores it with the draft's other overrides, which are kept.
     *
     * @param ShipmentDraft $draft           current draft the admin changed the point on
     * @param string        $channelCode     channel of the order, whose active profile is asked
     * @param string        $pointId         point id typed by the admin (untrusted)
     * @param int|null      $expectedVersion version the admin edited; null when no draft was stored yet
     *
     * @throws InvalidDraftEditException when the draft's service takes no recipient point or the id has the wrong shape (field `recipientPoint`); nothing is asked
     * @throws DraftConflictException    when the stored version differs
     */
    public function change(ShipmentDraft $draft, string $channelCode, string $pointId, ?int $expectedVersion): RecipientPointChange
    {
        $provider = $this->pointServices->providerFor($draft->request->getServiceCode());
        if (null === $provider || !PickupPoint::isValidId($pointId)) {
            throw new InvalidDraftEditException('recipientPoint');
        }

        $environment = null;

        try {
            $environment = $this->profiles->getActiveEnvironment($channelCode);
            $result = $this->directory->findPoint($this->profiles->getProfile($channelCode, $environment), $provider, $pointId);
        } catch (PolkurierApiException $exception) {
            $change = new RecipientPointChange(RecipientPointChangeOutcome::Failed, $exception->getCorrelationId(), errorCategory: $exception->getCategory());
            $this->log($change, $channelCode, $provider, $environment);

            return $change;
        }

        $correlationId = CorrelationId::generate();
        $point = $result->point;
        if (PickupPointLookupOutcome::Found !== $result->outcome || null === $point) {
            $change = new RecipientPointChange(
                PickupPointLookupOutcome::NotFound === $result->outcome ? RecipientPointChangeOutcome::NotFound : RecipientPointChangeOutcome::Rejected,
                $correlationId,
            );
            $this->log($change, $channelCode, $provider, $environment);

            return $change;
        }

        $recipientPoint = new RecipientPoint($point, $environment, $result->simulated);
        if (!$this->rule->fits($recipientPoint, $provider, $draft->request->getRecipient()->getCountryCode())) {
            $change = new RecipientPointChange(RecipientPointChangeOutcome::Unfit, $correlationId);
            $this->log($change, $channelCode, $provider, $environment);

            return $change;
        }

        $overrides = $draft->stored?->overrides ?? new DraftOverrides();
        $this->store->save($draft->shipmentId, $overrides->withRecipientPoint($recipientPoint), $expectedVersion);

        $change = new RecipientPointChange(RecipientPointChangeOutcome::Saved, $correlationId, $point->getDisplayName());
        $this->log($change, $channelCode, $provider, $environment);

        return $change;
    }

    /**
     * Drops the admin's point, so the draft uses the customer's choice again. Does nothing when the
     * draft holds no admin point.
     *
     * @param ShipmentDraft $draft           current draft
     * @param int|null      $expectedVersion version the admin edited; null when no draft was stored yet
     *
     * @return bool whether an admin point was removed
     *
     * @throws DraftConflictException when the stored version differs
     */
    public function restore(ShipmentDraft $draft, ?int $expectedVersion): bool
    {
        $overrides = $draft->stored?->overrides;
        if (null === $overrides?->recipientPoint) {
            return false;
        }

        $this->store->save($draft->shipmentId, $overrides->withRecipientPoint(null), $expectedVersion);

        return true;
    }

    private function log(RecipientPointChange $change, string $channelCode, string $provider, ?ApiEnvironment $environment): void
    {
        $context = [
            'channel' => $channelCode,
            'environment' => $environment?->value,
            'provider' => $provider,
            'outcome' => $change->outcome->value,
            'category' => $change->errorCategory?->value,
            'correlation_id' => $change->correlationId,
        ];
        if (RecipientPointChangeOutcome::Failed === $change->outcome) {
            $this->logger->warning('Polkurier recipient point change failed.', $context);
        } else {
            $this->logger->info('Polkurier recipient point change answered.', $context);
        }
    }
}
