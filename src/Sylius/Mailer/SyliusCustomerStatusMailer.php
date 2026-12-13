<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Mailer;

use Polkurier\SyliusPlugin\Application\Port\CustomerStatusMailer;
use Polkurier\SyliusPlugin\Application\StatusEmail\DueStatusEmail;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailDelivery;
use Polkurier\SyliusPlugin\Application\Tracking\CustomerOrderTracking;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Sylius\Component\Mailer\Provider\EmailProviderInterface;
use Sylius\Component\Mailer\Sender\SenderInterface;

/**
 * Sylius adapter of the CustomerStatusMailer port (ADR-0027 K7, K12, K13).
 *
 * Loads the order, takes the address of its customer (guests included) and hands the e-mail `polkurier_shipment_status` to
 * the Sylius mailer, so the shop can disable, re-route or re-template it in `sylius_mailer`. The address is read here and
 * never logged, returned or stored. Failures of the mailer or the template propagate to the use case, which records them.
 *
 * @internal
 */
final class SyliusCustomerStatusMailer implements CustomerStatusMailer
{
    /**
     * @param OrderRepositoryInterface<OrderInterface> $orders
     */
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly SenderInterface $sender,
        private readonly EmailProviderInterface $emails,
    ) {
    }

    /**
     * Whether the e-mail is enabled in `sylius_mailer.emails`. A shop that removed the e-mail altogether counts as disabled.
     */
    public function isEnabled(): bool
    {
        try {
            return $this->emails->getEmail(Emails::STATUS)->isEnabled();
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Sends the e-mail of one due entry to the customer of its order.
     *
     * @param DueStatusEmail $due the claimed e-mail
     *
     * @return StatusEmailDelivery Sent, NoRecipient (no customer or address) or OrderGone (no such order)
     *
     * @throws \Throwable when the mailer or the template fails
     */
    public function send(DueStatusEmail $due): StatusEmailDelivery
    {
        $order = $this->orders->find($due->orderId);
        if (!$order instanceof OrderInterface) {
            return StatusEmailDelivery::OrderGone;
        }

        $address = $order->getCustomer()?->getEmail();
        if (null === $address || '' === trim($address)) {
            return StatusEmailDelivery::NoRecipient;
        }

        $this->sender->send(Emails::STATUS, [$address], [
            'order' => $order,
            'shipment' => $this->shipment($order, $due->shipmentId),
            'channel' => $order->getChannel(),
            'localeCode' => $order->getLocaleCode(),
            'status' => $due->status,
            'statusKey' => CustomerOrderTracking::statusKey($due->status),
            'tracking' => $due->tracking,
        ]);

        return StatusEmailDelivery::Sent;
    }

    private function shipment(OrderInterface $order, int $shipmentId): ?ShipmentInterface
    {
        foreach ($order->getShipments() as $shipment) {
            if ($shipment instanceof ShipmentInterface && $shipment->getId() === $shipmentId) {
                return $shipment;
            }
        }

        return null;
    }
}
