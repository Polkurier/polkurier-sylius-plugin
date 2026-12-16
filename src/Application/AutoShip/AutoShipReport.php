<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\AutoShip;

/**
 * Result of the automatic "ship" for one Sylius shipment (ADR-0034 M7), returned to the admin actions.
 *
 * @internal
 */
final class AutoShipReport
{
    /**
     * @param AutoShipOutcome $outcome       what happened
     * @param string          $correlationId correlation id of the log lines
     * @param bool            $emailSent     whether the Sylius shipment confirmation e-mail was handed to the mailer
     */
    public function __construct(
        public readonly AutoShipOutcome $outcome,
        public readonly string $correlationId,
        public readonly bool $emailSent = false,
    ) {
    }
}
