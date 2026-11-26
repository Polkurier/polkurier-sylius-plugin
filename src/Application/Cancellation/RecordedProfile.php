<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * The API profile a cancellation or a cancellation check of a created order may use (R6b, G10, G15).
 *
 * Returned by RecordedProfileGuard only after the profile of the environment recorded on the shipment was found to
 * point to the host, account and transport of the order's `create_order` attempt. Carries the host and the account
 * fingerprint so that the attempt rows record the same values; never the token on its own.
 *
 * @internal
 */
final class RecordedProfile
{
    /**
     * @param ApiProfile $profile    profile of the recorded environment for the order's channel
     * @param string     $host       API host of that profile (no credentials)
     * @param string     $accountKey SubmissionAccountKey of that profile
     */
    public function __construct(
        public readonly ApiProfile $profile,
        public readonly string $host,
        public readonly string $accountKey,
    ) {
    }
}
