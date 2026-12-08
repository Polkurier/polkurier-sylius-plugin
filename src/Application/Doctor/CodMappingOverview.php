<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * Read port over the cash on delivery payment method mappings of every channel, for the diagnostics.
 *
 * Lets CodMappingCheck notice a channel without any COD mapping, where orders paid on delivery would silently get
 * Polkurier orders without COD. Implemented by the Doctrine adapter DoctrineCodMappingOverview.
 *
 * @internal
 */
interface CodMappingOverview
{
    /**
     * @return array<string, int> channel code => number of payment methods marked as cash on delivery; only channels
     *                            with at least one mapping appear
     */
    public function countByChannel(): array;
}
