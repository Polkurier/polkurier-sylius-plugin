<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Polkurier\SyliusPlugin\Application\Port\CustomerTrackingReader;
use Polkurier\SyliusPlugin\Application\Tracking\CustomerOrderTracking;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Customer\Context\CustomerContextInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Live Polkurier orders of each shipment of an order, for the tracking block of the shop account order page and the
 * shop's shipment e-mail (ADR-0025).
 *
 * Read-only bridge between shop templates and CustomerTrackingReader: the first call for an order reads all its
 * shipments in one query and later calls in the same request are answered from memory, which kernel.reset clears
 * between requests. It never calls the Polkurier API (invariant 1). The shop variant answers only the logged-in shop
 * customer who owns the order, as told by Sylius' customer context (invariant 6); the e-mail variant skips that check,
 * because e-mails are rendered from the admin panel, CLI or webhooks with nobody logged in, and it never throws: a failed
 * read must not stop an e-mail of the shop. Called by OrderTrackingExtension.
 *
 * @internal
 */
final class OrderTrackingRuntime implements RuntimeExtensionInterface, ResetInterface
{
    /** @var array<int, array<int, list<CustomerOrderTracking>>> order id => (shipment id => live orders) */
    private array $orders = [];

    public function __construct(
        private readonly CustomerTrackingReader $reader,
        private readonly CustomerContextInterface $customerContext,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Live Polkurier orders of every shipment of an order of the logged-in shop customer.
     *
     * The owner is checked before the memory, so an answer read for an e-mail earlier in the request is never handed to
     * another customer. A guest, an order without a customer or another customer's order costs no query.
     *
     * @param OrderInterface|null $order order shown on the account page; an unsaved order or null costs no query
     *
     * @return array<int, list<CustomerOrderTracking>> Sylius shipment id => its live orders, oldest first; empty when
     *                                                 the customer does not own the order, the channel has tracking off
     *                                                 or nothing was sent yet
     */
    public function trackingOf(?OrderInterface $order): array
    {
        $orderId = $order?->getId();
        if (null === $order || !is_int($orderId) || !$this->isOwnedByLoggedInCustomer($order)) {
            return [];
        }

        return $this->orders[$orderId] ??= $this->reader->liveOrdersOfOrder($orderId);
    }

    /**
     * Live Polkurier orders of every shipment of an order, without checking who is logged in.
     *
     * Exists for the shipment e-mail fragment, which is rendered where no shop customer is logged in (admin panel, CLI,
     * webhooks) and is sent to the order's customer anyway. Use it only where the order is already authorised, i.e. in
     * e-mails to the order's customer; never on a page a visitor can reach with an arbitrary order. A failed read is
     * logged by class only and answered with an empty list, so the e-mail goes out without the block; the next call reads
     * again.
     *
     * @param OrderInterface|null $order order the e-mail is about; an unsaved order or null costs no query
     *
     * @return array<int, list<CustomerOrderTracking>> Sylius shipment id => its live orders, oldest first; empty when
     *                                                 the channel has tracking off, nothing was sent yet or the
     *                                                 read failed
     */
    public function trackingForEmailOf(?OrderInterface $order): array
    {
        $orderId = $order?->getId();
        if (!is_int($orderId)) {
            return [];
        }

        try {
            return $this->orders[$orderId] ??= $this->reader->liveOrdersOfOrder($orderId);
        } catch (\Throwable $exception) {
            $this->logger->warning('Tracking of the order could not be read for an e-mail; the e-mail is sent without it.', [
                'exception_class' => $exception::class,
            ]);

            return [];
        }
    }

    public function reset(): void
    {
        $this->orders = [];
    }

    private function isOwnedByLoggedInCustomer(OrderInterface $order): bool
    {
        $customerId = $this->customerContext->getCustomer()?->getId();

        return null !== $customerId && $customerId === $order->getCustomer()?->getId();
    }
}
