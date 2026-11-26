<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Label address choice set by the admin in a stored draft, replacing the channel default (ADR-0011 P11a).
 *
 * The block `cover_address` prints another sender address on the label and orders the paid
 * `COVER_ADDRESS_SENDER` service, so "none" is a real choice, not the absence of one: it stops a
 * channel default for this shipment. A chosen template must belong to the order's channel; when it is
 * deleted later the choice stays and the draft reports it as a blocking problem.
 *
 * @internal
 */
final class CoverAddressOverride
{
    /**
     * @param bool     $enabled   false = no label address even if the channel has a default
     * @param int|null $addressId label address template of the order's channel; null with $enabled only
     *                            when the chosen template was deleted
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly ?int $addressId = null,
    ) {
    }

    public static function none(): self
    {
        return new self(false);
    }

    public static function chosen(int $addressId): self
    {
        return new self(true, $addressId);
    }
}
