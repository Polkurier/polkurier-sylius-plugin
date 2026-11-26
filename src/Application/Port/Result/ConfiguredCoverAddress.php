<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Shipment\Party;

/**
 * Label address template of a channel as returned by ShippingConfiguration (ADR-0011 P11a): the admin
 * label and the address as a domain Party (country PL, no point). Holds personal data; Party masks it
 * in dumps.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ConfiguredCoverAddress
{
    /**
     * @param int    $id    id of the polkurier_cover_address row
     * @param string $name  admin label, never sent to the API
     * @param Party  $party address printed on the label instead of the sender's
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly Party $party,
    ) {
    }
}
