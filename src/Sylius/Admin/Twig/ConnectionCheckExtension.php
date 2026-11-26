<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig function of the channel settings form for the soft "no successful production test yet" warning
 * (R9 S8). The work is done lazily by ConnectionCheckRuntime, so pages that never call it cost no query.
 *
 * @internal
 */
final class ConnectionCheckExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_production_connection_proven', [ConnectionCheckRuntime::class, 'provesProduction']),
        ];
    }
}
