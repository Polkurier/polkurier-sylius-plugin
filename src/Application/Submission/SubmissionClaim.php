<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * Everything recorded before a `create_order` request is sent (R6 intent record).
 *
 * ShipmentSubmissionStore::claim() writes it in one transaction: the shipment row moves from `draft`
 * to `submitting` (or is inserted in `submitting` when the admin never edited the draft) and a
 * `pending` attempt is added. Only after that commit may the request be sent, so a crash or timeout
 * always leaves the attempt's identity behind for reconciliation.
 *
 * @internal
 */
final class SubmissionClaim
{
    /**
     * @param int                  $shipmentId         Sylius shipment id
     * @param int|null             $expectedVersion    version of the stored draft row, or null when no row exists yet
     * @param ApiEnvironment       $environment        environment of the profile used; recorded on the shipment
     * @param string               $host               API host of that profile (no credentials)
     * @param string               $serviceCode        Polkurier service sent
     * @param array<string, mixed> $requestSnapshot    frozen request (RequestSnapshot::of()), IBAN masked
     * @param string               $requestFingerprint RequestSnapshot::fingerprint() of the request sent
     * @param SubmissionIdentity   $identity           external_* pair of this attempt
     * @param string               $correlationId      correlation id of this attempt, also used in logs
     * @param int|null             $adminUserId        Sylius admin user who confirmed, if known
     * @param bool                 $simulated          whether the mock transport will answer
     * @param \DateTimeImmutable   $now                time of the claim
     * @param string|null          $accountKey         SubmissionAccountKey of the profile used (E8)
     * @param PickupPoint|null     $recipientPoint     pickup point the request sends the parcel to, frozen for the customer
     *                                                 (ADR-0035 K17); null for a courier service
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly ?int $expectedVersion,
        public readonly ApiEnvironment $environment,
        public readonly string $host,
        public readonly string $serviceCode,
        public readonly array $requestSnapshot,
        public readonly string $requestFingerprint,
        public readonly SubmissionIdentity $identity,
        public readonly string $correlationId,
        public readonly ?int $adminUserId,
        public readonly bool $simulated,
        public readonly \DateTimeImmutable $now,
        public readonly ?string $accountKey = null,
        public readonly ?PickupPoint $recipientPoint = null,
    ) {
    }
}
