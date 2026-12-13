<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the quick action data of the Sylius admin order list (ADR-0026) to its row action template. The lookup lives in
 * OrderListActionRuntime and is only built when a template asks for it. The function does not authorize: the template
 * checks the admin role itself.
 *
 * @internal
 */
final class OrderListActionExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_order_list_targets', [OrderListActionRuntime::class, 'targets']),
        ];
    }
}
