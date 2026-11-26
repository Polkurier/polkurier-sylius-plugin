<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionAccountKey;

/**
 * Decides which API profile may act on an already created Polkurier order (R6b, G10, G15).
 *
 * Application-layer helper shared by CancelShipment and CheckCancellation. It reads the channel's profile of the
 * environment recorded on the shipment (never the channel's active one) from ApiProfileProvider and compares it with
 * the order's `create_order` attempt read from ShipmentSubmissionStore: same host, same account fingerprint (when
 * one was stored) and the same transport (mock or http) as the one that created the order. Anything else means the
 * call could reach another account or a transport that never saw the order, so no profile is returned.
 *
 * @internal
 */
final class RecordedProfileGuard
{
    /**
     * @param bool $simulated whether the configured transport is `mock`
     */
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly bool $simulated,
    ) {
    }

    /**
     * The profile that may cancel or check the shipment's order, or null when it must not be used.
     *
     * Never throws for a missing or broken profile: a PolkurierApiException of the provider is a mismatch too.
     *
     * @param ShipmentRecord $record      the active row of the shipment
     * @param string         $channelCode channel of the Sylius order the shipment belongs to
     *
     * @return RecordedProfile|null null when the profile is missing, the create attempt is not recorded, or its host,
     *                              account or transport differ from the profile and the configured transport
     */
    public function profileFor(ShipmentRecord $record, string $channelCode): ?RecordedProfile
    {
        if ($record->simulated !== $this->simulated) {
            return null;
        }

        $createAttempt = $this->submissions->lastAttempt($record->shipmentId, $record->externalOrderId, AttemptOperation::CreateOrder);
        if (null === $createAttempt) {
            return null;
        }

        try {
            $profile = $this->profileProvider->getProfile($channelCode, $record->environment);
        } catch (PolkurierApiException) {
            return null;
        }

        $accountKey = SubmissionAccountKey::of($profile);
        if ($profile->getHost() !== $createAttempt->host ||
            (null !== $createAttempt->accountKey && !hash_equals($createAttempt->accountKey, $accountKey))) {
            return null;
        }

        return new RecordedProfile($profile, $profile->getHost(), $accountKey);
    }
}
