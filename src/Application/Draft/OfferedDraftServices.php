<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Carrier\ActiveAccountServices;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;

/**
 * Lists the Polkurier services the admin may choose for one shipment draft (ADR-0014 W6-D5).
 *
 * Application layer query between the draft form (admin adapter) and the stored carrier lists: the services the
 * channel's ACTIVE account lists (ActiveAccountServices::offeredCarriers()) that the plugin can ship with
 * (PointServiceRegistry::isSupportedService(), the rule of the shipping method mapping form too), plus the draft's
 * effective service and the mapping's default when the list lacks them, so a choice is never dropped silently (W6-D3).
 * The other account of the channel and other channels never contribute, so a sandbox service is not offered while
 * production is active. Reads stored snapshots only (memoized per request by ChannelCarrierCatalogs); never calls the API.
 *
 * @internal
 */
final class OfferedDraftServices
{
    public function __construct(
        private readonly ActiveAccountServices $services,
        private readonly PointServiceRegistry $registry,
    ) {
    }

    /**
     * @param string        $channelCode channel of the order
     * @param ShipmentDraft $draft       the draft shown or saved: supplies its effective and default service
     *
     * @return array<string, DraftServiceChoice> by service code: the account's services ordered by name, then the draft's
     *                                           services the account does not offer
     */
    public function forDraft(string $channelCode, ShipmentDraft $draft): array
    {
        $choices = [];
        $listed = [];
        foreach ($this->services->offeredCarriers($channelCode) as $carrier) {
            $code = $carrier->getCode();
            $listed[$code] = true;
            if (!$this->registry->isSupportedService($carrier)) {
                continue;
            }
            $choices[$code] = new DraftServiceChoice(
                $code,
                $carrier->getName(),
                null !== $this->registry->providerForCarrier($carrier),
                true,
                $code === $draft->defaultServiceCode,
            );
        }
        uasort($choices, static fn (DraftServiceChoice $a, DraftServiceChoice $b): int => [$a->name, $a->code] <=> [$b->name, $b->code]);

        $effective = $draft->request->getServiceCode();
        if ('' !== $effective && !isset($choices[$effective])) {
            $choices[$effective] = new DraftServiceChoice(
                $effective,
                $draft->serviceName ?? $effective,
                $draft->pointService,
                isset($listed[$effective]),
                $effective === $draft->defaultServiceCode,
            );
        }
        $default = $draft->defaultServiceCode;
        if (null !== $default && !isset($choices[$default])) {
            $choices[$default] = new DraftServiceChoice(
                $default,
                $draft->defaultServiceName ?? $default,
                $draft->defaultPointService ?? null !== $this->registry->providerFor($default),
                isset($listed[$default]),
                true,
            );
        }

        return $choices;
    }
}
