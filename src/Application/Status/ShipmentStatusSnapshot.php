<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrder;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * What the plugin last learnt about the status of a created Polkurier order, and when it looks again (R8).
 *
 * Read model carried by ShipmentRecord and built from the status columns of the active `polkurier_shipment` row;
 * written only through ShipmentStatusStore. The polling policy decides from it when the next automatic check is
 * due, and the admin pages render the badge, the dates and the last failure from it without any API call.
 * An empty snapshot (all null) means the order has never been checked.
 *
 * @internal
 */
final class ShipmentStatusSnapshot
{
    /**
     * @param string|null             $code        raw `status_code` of the last successful read, also an unknown one
     * @param \DateTimeImmutable|null $statusDate  when the carrier status was set, as the API reported it
     * @param \DateTimeImmutable|null $deliveredAt delivery time, as the API reported it
     * @param \DateTimeImmutable|null $checkedAt   last successful read
     * @param \DateTimeImmutable|null $changedAt   when a read first saw the current code
     * @param \DateTimeImmutable|null $nextCheckAt next automatic check; null stops the automatic checks
     * @param int                     $failures    failed checks in a row since the last successful read
     * @param StatusCheckFailure|null $error       why the last check failed, while $failures > 0
     *
     * @throws \InvalidArgumentException for a code that is not a status token or a negative failure count
     */
    public function __construct(
        public readonly ?string $code = null,
        public readonly ?\DateTimeImmutable $statusDate = null,
        public readonly ?\DateTimeImmutable $deliveredAt = null,
        public readonly ?\DateTimeImmutable $checkedAt = null,
        public readonly ?\DateTimeImmutable $changedAt = null,
        public readonly ?\DateTimeImmutable $nextCheckAt = null,
        public readonly int $failures = 0,
        public readonly ?StatusCheckFailure $error = null,
    ) {
        if (null !== $code && 1 !== preg_match(FoundOrder::STATUS_CODE_PATTERN, $code)) {
            throw new \InvalidArgumentException('The status code is not a status token.');
        }
        if ($failures < 0) {
            throw new \InvalidArgumentException('The failure count cannot be negative.');
        }
    }

    /**
     * The status of the last successful read.
     *
     * @return PolkurierOrderStatus Unknown when never read or when the code is not known to the plugin
     */
    public function status(): PolkurierOrderStatus
    {
        return PolkurierOrderStatus::fromCode($this->code);
    }

    /**
     * Whether the automatic checks still look at this order.
     */
    public function isPolled(): bool
    {
        return null !== $this->nextCheckAt;
    }

    /**
     * Whether the admin should look at the order: the service reports it cancelled while the plugin still holds it
     * as created (ADR-0016 Q2), or the automatic checks gave up after too many failures in a row.
     */
    public function needsAttention(): bool
    {
        return PolkurierOrderStatus::Cancelled === $this->status() || $this->failures >= StatusPollingPolicy::MAX_FAILURES;
    }
}
