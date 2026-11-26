<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * What the admin's "release" action ended with (R6 S3, D16, E5–E7): the attempt was released and the
 * shipment is a draft again, or nothing changed (the reason is a ReleaseRefusal).
 *
 * @internal
 */
enum ReleaseOutcome: string
{
    case Released = 'released';
    case Refused = 'refused';
}
