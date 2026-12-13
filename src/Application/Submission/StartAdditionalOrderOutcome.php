<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * What the admin's "additional parcel" action ended with (ADR-0024).
 *
 * Started means the slot's created order was detached and the shipment has a draft for the next order; Refused means
 * nothing was recorded (the reason is a StartAdditionalOrderRefusal). Neither calls the Polkurier API.
 *
 * @internal
 */
enum StartAdditionalOrderOutcome: string
{
    case Started = 'started';
    case Refused = 'refused';
}
