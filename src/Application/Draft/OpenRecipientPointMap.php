<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\PickupPoint\OpenAdminPointsMap;
use Polkurier\SyliusPlugin\Application\PickupPoint\PointsMapOpening;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;

/**
 * Prepares the Polkurier points map for choosing the recipient point of a shipment draft in the admin (ADR-0012 P3).
 *
 * Application layer use case behind the "choose on the map" live action of the draft's pickup point card. It resolves
 * the map provider of the draft's service (PointServiceRegistry) and the recipient's country, and leaves the token, the
 * log and the outcome to OpenAdminPointsMap, shared with the sender's drop-off point card (ADR-0037). The point chosen
 * on the map is confirmed and stored by OverrideRecipientPoint, not here. Never throws for API or configuration
 * failures and never logs the token.
 *
 * @internal
 */
final class OpenRecipientPointMap
{
    public function __construct(
        private readonly OpenAdminPointsMap $maps,
        private readonly PointServiceRegistry $pointServices,
    ) {
    }

    /**
     * Hands out the map token of the channel's active account for the draft's recipient point.
     *
     * @param ShipmentDraft $draft       current draft whose recipient point the admin wants to choose
     * @param string        $channelCode channel of the order, whose active profile is used
     *
     * @return PointsMapOpening Ready with the token, provider, country and environment; otherwise why not
     */
    public function open(ShipmentDraft $draft, string $channelCode): PointsMapOpening
    {
        return $this->maps->open($channelCode, $this->providerFor($draft), $draft->request->getRecipient()->getCountryCode(), 'recipient');
    }

    /**
     * Map widget provider of the draft's service, so the admin card offers the map only where it can work.
     *
     * @param ShipmentDraft $draft current draft
     *
     * @return string|null null when the draft's service takes no recipient point or has no known provider
     */
    public function providerFor(ShipmentDraft $draft): ?string
    {
        return $this->pointServices->providerFor($draft->request->getServiceCode());
    }
}
