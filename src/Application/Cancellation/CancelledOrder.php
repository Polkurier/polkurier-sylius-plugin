<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Read model of one cancelled Polkurier order kept as an inactive history row of a shipment (R6b, G2, G3).
 *
 * Shown on the shipment draft page after the shipment returned to `draft`. Holds identifiers, amounts and dates
 * only: the frozen request (recipient data) is not kept on a history row.
 *
 * @internal
 */
final class CancelledOrder
{
    /**
     * @param string             $orderNumber     Polkurier order number
     * @param list<string>       $waybills        waybill numbers the order had
     * @param ApiEnvironment     $environment     environment the order was created in
     * @param string             $serviceCode     Polkurier service of the order
     * @param bool               $simulated       whether the mock transport created it
     * @param \DateTimeImmutable $submittedAt     when the create attempt was claimed
     * @param \DateTimeImmutable $cancelledAt     when the cancellation was recorded
     * @param int|null           $grossPriceMinor gross price in grosze, if known
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly array $waybills,
        public readonly ApiEnvironment $environment,
        public readonly string $serviceCode,
        public readonly bool $simulated,
        public readonly \DateTimeImmutable $submittedAt,
        public readonly \DateTimeImmutable $cancelledAt,
        public readonly ?int $grossPriceMinor = null,
    ) {
    }
}
