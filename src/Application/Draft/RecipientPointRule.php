<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Port\Result\RecipientPoint;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Whether a recipient pickup point may still be sent with a shipment (ADR-0011 P11).
 *
 * Application layer rule shared by PrepareShipmentDraft (for the customer's and the admin's point) and
 * OverrideRecipientPoint (before the admin's point is stored). A point fits when it belongs to the
 * network of the mapped service, was confirmed by the transport in use (a simulated point only on the
 * mock transport, a real one only on `http`) and lies in the country of the delivery address. A point
 * confirmed in the other environment of the same transport still fits; the draft only warns about it.
 *
 * @internal
 */
final class RecipientPointRule
{
    /**
     * @param string $transport configured transport (`mock` or `http`)
     */
    public function __construct(private readonly string $transport)
    {
    }

    /**
     * @param RecipientPoint $point       the stored point
     * @param string|null    $provider    network of the mapped service (PointServiceRegistry::providerFor()); null fits nothing
     * @param string         $countryCode ISO country of the delivery address, any case
     */
    public function fits(RecipientPoint $point, ?string $provider, string $countryCode): bool
    {
        return null !== $provider &&
            $point->point->getProvider() === $provider &&
            $point->simulated === ApiTransport::isSimulated($this->transport) &&
            $point->point->getCountryCode() === strtoupper($countryCode);
    }

    /**
     * True when both environments are known and differ, e.g. a point confirmed in the sandbox while the
     * channel now ships from production.
     */
    public function environmentDiffers(RecipientPoint $point, ?ApiEnvironment $activeEnvironment): bool
    {
        return null !== $point->environment && null !== $activeEnvironment && $point->environment !== $activeEnvironment;
    }
}
