<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * A created order whose automatic status check is due, as ShipmentStatusStore::dueForStatusSync() lists it (R8).
 *
 * Carries only what the cron run needs to pick and group the work: the channel whose profile serves the order and
 * the environment recorded with it. The use case reads the full row itself under the shipment's lock before calling
 * the API.
 *
 * @internal
 */
final class DueStatusCheck
{
    public function __construct(
        public readonly int $shipmentId,
        public readonly string $externalOrderId,
        public readonly ApiEnvironment $environment,
        public readonly \DateTimeImmutable $nextCheckAt,
        public readonly string $channelCode,
    ) {
    }
}
