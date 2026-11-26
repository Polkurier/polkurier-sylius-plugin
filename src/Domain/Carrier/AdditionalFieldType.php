<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * Kind of a carrier-specific additional field (`available_carriers` → `additional_data.additional_fields[].type`,
 * PDF v1.14 since API 1.10): a choice from the listed options or free text.
 *
 * @internal
 */
enum AdditionalFieldType: string
{
    case Select = 'SELECT';
    case Text = 'TEXT';
}
