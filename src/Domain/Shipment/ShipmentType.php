<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Kind of consignment sent as `shipmenttype` in `create_order` and `order_valuation_v2`
 * (PDF v1.14 table SHIPMENT_TYPE; `docs/api-contracts.md` 6.5).
 *
 * @internal
 */
enum ShipmentType: string
{
    case Envelope = 'envelope';
    case Box = 'box';
    case Palette = 'palette';
}
