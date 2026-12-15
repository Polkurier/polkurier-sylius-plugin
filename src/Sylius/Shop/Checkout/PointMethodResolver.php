<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShippingMethodMappingRepositoryInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Tells whether a shipping method needs a pickup point in a channel and through which map provider
 * (ADR-0008, decision 12, narrowed in R5 P8 by courier mappings).
 *
 * The single decision point of the checkout: the point actions, the checkout validation, the completion
 * listener and the shop Twig helpers all ask here and never read the mapping themselves. A mapped method
 * needs a point when PointServiceRegistry::requiresPoint() says so for its service and the mapping's
 * derived `requires_point` flag; the registry's provider always wins, so a service the installation knows
 * as a point service needs a point even when its mapping says courier (fail-closed). Only a mapping whose
 * service is unknown to the registry and stored as courier lets the method through without a point; an
 * unknown service stored as a point service, or a mapping without a service, blocks the checkout.
 *
 * Reads the stored mapping and the installation's registry only, never an account's carrier catalog or
 * the API. Answers are memoised for the request (one scalar query per channel), since validation of
 * a cart with several shipments asks repeatedly; reset between requests by `kernel.reset`.
 *
 * @internal
 */
final class PointMethodResolver implements ResetInterface
{
    /** @var array<string, PointMethod|null> */
    private array $resolved = [];

    /** @var array<string, array<string, array{service_code: string|null, requires_point: bool}>> */
    private array $channels = [];

    /**
     * @param ShippingMethodMappingRepositoryInterface<ShippingMethodMappingInterface> $mappings
     */
    public function __construct(
        private readonly ShippingMethodMappingRepositoryInterface $mappings,
        private readonly PointServiceRegistry $registry,
    ) {
    }

    /**
     * Resolves whether the method needs a pickup point in the channel.
     *
     * @param string $channelCode        channel of the order
     * @param string $shippingMethodCode method chosen for the shipment
     *
     * @return PointMethod|null null when the method needs no pickup point in that channel (no mapping, or
     *                          a courier mapping of a service the registry does not know as a point
     *                          service); a PointMethod with a null provider blocks the checkout
     */
    public function resolve(string $channelCode, string $shippingMethodCode): ?PointMethod
    {
        $key = $channelCode . "\0" . $shippingMethodCode;
        if (array_key_exists($key, $this->resolved)) {
            return $this->resolved[$key];
        }

        $mapping = $this->channelMappings($channelCode)[$shippingMethodCode] ?? null;
        $serviceCode = $mapping['service_code'] ?? null;
        if (null === $mapping) {
            $method = null;
        } elseif (null === $serviceCode || '' === $serviceCode) {
            $method = new PointMethod('', null);
        } elseif ($this->registry->requiresPoint($serviceCode, $mapping['requires_point'])) {
            $method = new PointMethod($serviceCode, $this->registry->providerFor($serviceCode));
        } else {
            $method = null;
        }

        return $this->resolved[$key] = $method;
    }

    /**
     * The stored mappings of the channel, read once per request with one scalar query.
     *
     * @return array<string, array{service_code: string|null, requires_point: bool}>
     */
    private function channelMappings(string $channelCode): array
    {
        return $this->channels[$channelCode] ??= $this->mappings->findPointResolutionsByChannelCode($channelCode);
    }

    /** Forgets the answers of the finished request. */
    public function reset(): void
    {
        $this->resolved = [];
        $this->channels = [];
    }
}
