<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * Whether a lock or cache store is seen by every application server (ADR-0018 D7, ADR-0017 L-4).
 *
 * `unknown` is the honest answer for an adapter the classifier does not recognise; it is never reported as shared.
 *
 * @internal
 */
enum StoreKind: string
{
    case Local = 'local';
    case Shared = 'shared';
    case Unknown = 'unknown';
}
