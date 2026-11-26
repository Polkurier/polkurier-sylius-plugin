<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * How fast Polkurier pays out cash on delivery, sent as `COD.codtype`.
 *
 * `16D` exists in the API tables but `create_order` refuses it (SDK `CodTypeEnum`), so the plugin
 * never offers it (ADR-0011, D6).
 *
 * @internal
 */
enum CodSettlement: string
{
    /** Term a draft inherits until the admin chooses another one (ADR-0011 D6, ADR-0014 W4-D2). */
    public const DEFAULT = self::Standard;

    case Standard = 'S';
    case OneDay = '1D';
    case FourDays = '4D';
}
