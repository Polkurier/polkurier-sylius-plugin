<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig function of the admin order page that exposes the Polkurier shipment draft (ADR-0011, decision 8).
 * The work is done lazily by ShipmentDraftRuntime, so registering the extension costs nothing on the
 * pages that never call it.
 *
 * @internal
 */
final class ShipmentDraftExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_shipment_draft', [ShipmentDraftRuntime::class, 'draftOf']),
            new TwigFunction('polkurier_sylius_shipment_draft_preparable', [ShipmentDraftRuntime::class, 'canPrepare']),
        ];
    }
}
