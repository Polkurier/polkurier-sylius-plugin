<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;

/**
 * Lists the Polkurier services a shipping method of a channel may be mapped to (ADR-0008, decisions 4
 * and 8; ADR-0011 P8).
 *
 * Two kinds qualify. A point service: the stored snapshot of at least one account of the channel
 * (sandbox or production) requires a recipient point for it and PointServiceRegistry knows its map
 * widget provider. A courier service: the registry does not know the code and EVERY account listing it
 * describes it as door-to-door (PointServiceRegistry::isCourierService). Fail-closed: an unregistered
 * service that any account lists with a required, unknown or optional recipient point, or with a
 * required sender point of a provider the registry does not know (ADR-0011 P10), is not mappable at all. Reads stored snapshots only and never calls the API,
 * so the mapping form can use it on every request; an account without a usable profile or snapshot
 * simply contributes nothing. Whether one account's entry qualifies is PointServiceRegistry::isSupportedService(), the rule
 * the shipment draft's service choice uses too (ADR-0014 W6-D5); this class adds the cross-account conditions.
 *
 * @internal
 */
final class MappableServices
{
    public function __construct(
        private readonly ChannelCarrierCatalogs $catalogs,
        private readonly PointServiceRegistry $registry,
    ) {
    }

    /**
     * @param string $channelCode channel whose accounts are consulted
     *
     * @return array<string, MappableService> options keyed by service code, ordered by name
     */
    public function forChannel(string $channelCode): array
    {
        /** @var array<string, list<array{ApiEnvironment, Carrier}>> $listed */
        $listed = [];
        foreach ($this->catalogs->forChannel($channelCode) as $environment => $snapshot) {
            foreach ($snapshot?->list->getCarriers() ?? [] as $carrier) {
                $listed[$carrier->getCode()][] = [ApiEnvironment::from($environment), $carrier];
            }
        }

        $options = [];
        foreach ($listed as $code => $entries) {
            $code = (string) $code;
            $option = null !== $this->registry->providerFor($code)
                ? $this->pointOption($code, $entries)
                : ($this->isCourierEverywhere($entries)
                    ? new MappableService($code, $entries[0][1]->getName(), false, null, array_column($entries, 0))
                    : null);
            if (null !== $option) {
                $options[$code] = $option;
            }
        }

        uasort($options, static fn (MappableService $a, MappableService $b): int => [$a->name, $a->code] <=> [$b->name, $b->code]);

        return $options;
    }

    /**
     * @param list<array{ApiEnvironment, Carrier}> $entries accounts listing the service, with their entry
     */
    private function pointOption(string $code, array $entries): ?MappableService
    {
        $name = null;
        $provider = null;
        $environments = [];
        foreach ($entries as [$environment, $carrier]) {
            if (!$this->registry->isSupportedService($carrier)) {
                continue;
            }
            $provider = $this->registry->providerFor($code);
            $name ??= $carrier->getName();
            $environments[] = $environment;
        }

        return null === $provider ? null : new MappableService($code, $name ?? $code, true, $provider, $environments);
    }

    /**
     * @param list<array{ApiEnvironment, Carrier}> $entries
     */
    private function isCourierEverywhere(array $entries): bool
    {
        foreach ($entries as [, $carrier]) {
            if (!$this->registry->isSupportedService($carrier)) {
                return false;
            }
        }

        return true;
    }
}
