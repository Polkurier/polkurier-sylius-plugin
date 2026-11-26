<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * What the admin's "create shipment" action ended with (R6, ADR-0013).
 *
 * Created, NotSent, Rejected and Unknown describe an attempt that was claimed and recorded; Refused
 * means nothing was claimed and nothing was sent (the reason is a CreateShipmentRefusal). Only NotSent
 * and Rejected prove that no Polkurier order exists; Unknown blocks a new attempt until reconciliation.
 *
 * @internal
 */
enum CreateShipmentOutcome: string
{
    case Created = 'created';
    case NotSent = 'not_sent';
    case Rejected = 'rejected';
    case Unknown = 'unknown';
    case Refused = 'refused';
}
