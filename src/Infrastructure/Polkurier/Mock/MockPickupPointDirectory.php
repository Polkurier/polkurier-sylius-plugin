<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Port\PickupPointDirectory;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupResult;
use Polkurier\SyliusPlugin\Application\Port\SimulatedPickupPointCatalog;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * PickupPointDirectory of the default `mock` transport: a few fictitious points per provider, without
 * any network traffic (ADR-0009, decision 16).
 *
 * Every provider offers the same three ids: two Polish points and one Czech point, so the country
 * check of the checkout can be tried end to end. The checkout's simulated picker lists them through
 * simulatedPoints() instead of the real map widget. Every result is flagged `simulated`; the addresses
 * are invented and belong to no real point. SIMPL02 has no name, like a real InPost locker, so the
 * checkout shows its id instead.
 *
 * @internal
 */
final class MockPickupPointDirectory implements PickupPointDirectory, SimulatedPickupPointCatalog
{
    private const POINTS = [
        ['SIMPL01', 'Punkt symulowany 1', 'ul. Testowa 1', 'Warszawa', '00-001', 'PL', true],
        ['SIMPL02', '', 'ul. Testowa 2', 'Kraków', '30-001', 'PL', false],
        ['SIMCZ01', 'Simulovaný bod 1', 'Testovací 1', 'Praha', '110 00', 'CZ', false],
    ];

    public function findPoint(ApiProfile $profile, string $provider, string $pointId): PickupPointLookupResult
    {
        if (!in_array($provider, PointServiceRegistry::PROVIDERS, true) || !PickupPoint::isValidId($pointId)) {
            return PickupPointLookupResult::rejected(true);
        }

        foreach ($this->simulatedPoints($provider) as $point) {
            if ($point->getId() === $pointId) {
                return PickupPointLookupResult::found($point, true);
            }
        }

        return PickupPointLookupResult::notFound(true);
    }

    /**
     * Lists the fictitious points of one provider, for the simulated picker of the checkout.
     *
     * @param string $provider map widget provider
     *
     * @return list<PickupPoint> empty for a provider the map widget does not know
     */
    public function simulatedPoints(string $provider): array
    {
        if (!in_array($provider, PointServiceRegistry::PROVIDERS, true)) {
            return [];
        }

        return array_map(
            static fn (array $row): PickupPoint => new PickupPoint($provider, ...$row),
            self::POINTS,
        );
    }
}
