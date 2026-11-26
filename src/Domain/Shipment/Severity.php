<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Weight of a validation problem: an error blocks sending the shipment, a warning only informs.
 *
 * @internal
 */
enum Severity: string
{
    case Error = 'error';
    case Warning = 'warning';
}
