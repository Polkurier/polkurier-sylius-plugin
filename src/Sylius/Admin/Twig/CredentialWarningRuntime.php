<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Application\Port\CredentialGaps;
use Polkurier\SyliusPlugin\Application\Port\Result\CredentialGap;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Sylius\Component\Shipping\Model\ShippingMethodInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Data of the admin credentials warning (ADR-0008, change before R6): the channels in which a mapped
 * shipping method cannot work because the active environment has no complete API profile.
 *
 * Feeds the alert on the Sylius shipping method index and update pages and the "no_credentials" flag of
 * the mapping grid. Each variant of CredentialGaps is queried at most once per request (one query); the
 * memo is cleared on kernel.reset so a long-running worker never serves a stale warning.
 *
 * @internal
 */
final class CredentialWarningRuntime implements RuntimeExtensionInterface, ResetInterface
{
    /** @var list<CredentialGap>|null */
    private ?array $usable = null;

    /** @var array<int, true>|null */
    private ?array $mappingIds = null;

    public function __construct(private readonly CredentialGaps $gaps)
    {
    }

    /**
     * Channels to warn about on the shipping method index: one entry per channel in which at least one
     * usable mapped shipping method lacks credentials.
     *
     * @return list<CredentialGap>
     */
    public function forShippingMethods(): array
    {
        $byChannel = [];
        foreach ($this->usable() as $gap) {
            $byChannel[$gap->channelCode] ??= $gap;
        }

        return array_values($byChannel);
    }

    /**
     * Channels to warn about on the update page of one shipping method; empty for an unsaved method.
     *
     * @return list<CredentialGap>
     */
    public function forShippingMethod(?ShippingMethodInterface $method): array
    {
        $id = $method?->getId();
        if (!is_int($id)) {
            return [];
        }

        return array_values(array_filter(
            $this->usable(),
            static fn (CredentialGap $gap): bool => $gap->shippingMethodId === $id,
        ));
    }

    /** Whether the mapping's channel has no complete profile for its active environment (grid flag). */
    public function lacksCredentials(ShippingMethodMappingInterface $mapping): bool
    {
        $id = $mapping->getId();
        if (!is_int($id)) {
            return false;
        }

        if (null === $this->mappingIds) {
            $this->mappingIds = [];
            foreach ($this->gaps->find(false) as $gap) {
                $this->mappingIds[$gap->mappingId] = true;
            }
        }

        return isset($this->mappingIds[$id]);
    }

    public function reset(): void
    {
        $this->usable = null;
        $this->mappingIds = null;
    }

    /** @return list<CredentialGap> */
    private function usable(): array
    {
        return $this->usable ??= $this->gaps->find(true);
    }
}
