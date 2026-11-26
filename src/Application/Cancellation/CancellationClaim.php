<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Everything recorded before a `cancel_order` request is sent (R6b intent record, G1).
 *
 * ShipmentCancellationStore::begin() writes it in one transaction: the `created` row moves to `cancelling`
 * (cancel_requested_at = $now) and a `pending` `cancel_order` attempt is added. Only after that commit may the
 * request be sent, so a crash or timeout always leaves a `cancelling` row that turns `cancel_unknown`.
 *
 * @internal
 */
final class CancellationClaim
{
    /**
     * @param int            $shipmentId      Sylius shipment id
     * @param string         $externalOrderId external_order_id of the created order's attempt; must still be the row's
     * @param int            $expectedVersion version of the `created` row read before the claim
     * @param ApiEnvironment $environment     environment recorded on the shipment (the profile used)
     * @param string         $host            API host of that profile (no credentials)
     * @param string|null    $accountKey      SubmissionAccountKey of that profile
     * @param string         $correlationId   correlation id of this attempt, also used in logs
     * @param int|null       $adminUserId     Sylius admin user who confirmed, if known
     * @param bool           $simulated       whether the mock transport will answer
     * @param \DateTimeImmutable $now         time of the claim (cancel_requested_at, attempt started_at)
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly string $externalOrderId,
        public readonly int $expectedVersion,
        public readonly ApiEnvironment $environment,
        public readonly string $host,
        public readonly ?string $accountKey,
        public readonly string $correlationId,
        public readonly ?int $adminUserId,
        public readonly bool $simulated,
        public readonly \DateTimeImmutable $now,
    ) {
    }
}
