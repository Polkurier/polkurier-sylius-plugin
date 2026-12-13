<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig function `polkurier_sylius_bulk_return(shipmentId)` of the shipment draft and Polkurier order pages: the route
 * parameters of the bulk shipping page the admin came from (ADR-0028 follow-up). The work is done lazily by
 * BulkReturnRuntime, so registering the extension costs nothing on the pages that never call it.
 *
 * @internal
 */
final class BulkReturnExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('polkurier_sylius_bulk_return', [BulkReturnRuntime::class, 'returnParameters'])];
    }
}
