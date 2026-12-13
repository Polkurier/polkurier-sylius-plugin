<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\StatusEmail;

use Polkurier\SyliusPlugin\Application\Tracking\CustomerOrderTracking;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * One customer e-mail that is due (ADR-0027): a live, real Polkurier order whose current status is one its channel e-mails
 * about, observed recently, with no entry in the log that forbids it.
 *
 * Read model returned by StatusEmailStore::due(), claimed and settled by SendDueStatusEmails and rendered by the
 * CustomerStatusMailer adapter. It carries identifiers and the customer-safe tracking values of ADR-0025 only; never the
 * customer's e-mail address, which the adapter reads from the Sylius order when it sends.
 *
 * @internal
 */
final class DueStatusEmail
{
    /**
     * @param int                   $orderId         id of the Sylius order
     * @param int                   $shipmentId      id of the Sylius shipment
     * @param string                $externalOrderId attempt marker of the Polkurier order; the key of the log (K4)
     * @param string                $channelCode     channel of the order
     * @param PolkurierOrderStatus  $status          the current status, one of PolkurierOrderStatus::customerEmailStatuses()
     * @param CustomerOrderTracking $tracking        waybills, customer link and delivery date of this Polkurier order (K5, K13)
     * @param int                   $attempts        sends already made for this pair (0 for a new one, more after failures)
     */
    public function __construct(
        public readonly int $orderId,
        public readonly int $shipmentId,
        public readonly string $externalOrderId,
        public readonly string $channelCode,
        public readonly PolkurierOrderStatus $status,
        public readonly CustomerOrderTracking $tracking,
        public readonly int $attempts = 0,
    ) {
    }
}
