<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Key of the place a confirmed `create_order` goes to: the transport (simulated or real) and the Polkurier
 * account of the channel (SEC-2, audit finding M-2, ADR-0013).
 *
 * The confirmation page puts it into its form next to the request fingerprint; CreateShipment computes it
 * again inside the shipment lock and refuses with CreateShipmentRefusal::AccountChanged when they differ, so
 * an order cannot reach another (possibly paid, production) account than the one the admin saw, for example
 * after the channel was switched to production in another tab. A SHA-256 over the transport and
 * SubmissionAccountKey (environment, API URL, login); it never contains the token and reveals nothing an
 * admin of the page does not already see.
 *
 * @internal
 */
final class ConfirmationTarget
{
    private function __construct()
    {
    }

    /**
     * Target key of the given account and transport.
     *
     * @param ApiProfile $profile   active profile of the channel at the moment of the computation
     * @param bool       $simulated whether the transport is `mock` (nothing is sent to Polkurier)
     *
     * @return string 64 lowercase hex characters
     */
    public static function key(ApiProfile $profile, bool $simulated): string
    {
        return hash('sha256', ($simulated ? ApiTransport::Mock : ApiTransport::Http)->value . "\0" . SubmissionAccountKey::of($profile));
    }
}
