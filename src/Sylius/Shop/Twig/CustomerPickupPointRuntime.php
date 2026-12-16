<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Polkurier\SyliusPlugin\Application\Port\CustomerPickupPointReader;
use Polkurier\SyliusPlugin\Application\Port\Result\CustomerPickupPoint;
use Polkurier\SyliusPlugin\Domain\Carrier\CarrierBrand;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Customer\Context\CustomerContextInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Pickup points of an order's shipments for its customer: the block of the shop account order page and the e-mail
 * fragment the shop includes in its order confirmation (ADR-0035).
 *
 * Read-only bridge between shop templates and CustomerPickupPointReader: the first call for an order reads all its
 * shipments in one query and later calls in the same request are answered from memory, which kernel.reset clears
 * between requests. It never calls the Polkurier API. The account variant answers only the logged-in shop customer who
 * owns the order (K8); the e-mail variant skips that check, because e-mails are rendered from the checkout, the admin
 * panel or CLI, and it never fails: the order confirmation is sent while the order is being completed, so a broken read
 * is logged by exception class only and the e-mail goes out without the point (K10). Called by
 * CustomerPickupPointExtension.
 *
 * @internal
 */
final class CustomerPickupPointRuntime implements RuntimeExtensionInterface, ResetInterface
{
    /** @var array<int, array<int, non-empty-list<CustomerPickupPoint>>> order id => (shipment id => its points) */
    private array $orders = [];

    public function __construct(
        private readonly CustomerPickupPointReader $reader,
        private readonly CustomerContextInterface $customerContext,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Pickup points of the shipments of an order of the logged-in shop customer.
     *
     * The owner is checked before the memory, so an answer read for an e-mail earlier in the request is never handed to
     * another customer. A guest, an order without a customer or another customer's order costs no query.
     *
     * @param OrderInterface|null $order order shown on the account page; an unsaved order or null costs no query
     *
     * @return array<int, non-empty-list<CustomerPickupPoint>> Sylius shipment id => its points (K5); empty when the
     *                                                          customer does not own the order or no shipment has a point
     *                                                          to show
     */
    public function pointsOf(?OrderInterface $order): array
    {
        $orderId = $order?->getId();
        if (null === $order || !is_int($orderId) || !$this->isOwnedByLoggedInCustomer($order)) {
            return [];
        }

        return $this->orders[$orderId] ??= $this->reader->pointsOfOrder($orderId);
    }

    /**
     * Pickup points of the shipments of an order, without checking who is logged in and without ever failing.
     *
     * Exists for the e-mail fragment, which is rendered where no shop customer may be logged in and is sent to the
     * order's customer anyway. Use it only in e-mails to the order's customer; never on a page a visitor can reach with
     * an arbitrary order.
     *
     * @param OrderInterface|null $order order the e-mail is about; an unsaved order or null costs no query
     *
     * @return array<int, non-empty-list<CustomerPickupPoint>> Sylius shipment id => its points (K5); empty when no
     *                                                          shipment has a point to show or the read failed
     */
    public function pointsForEmailOf(?OrderInterface $order): array
    {
        $orderId = $order?->getId();
        if (!is_int($orderId)) {
            return [];
        }

        try {
            return $this->orders[$orderId] ??= $this->reader->pointsOfOrder($orderId);
        } catch (\Throwable $exception) {
            $this->logger->warning('Pickup point of the order could not be read for an e-mail; the e-mail is sent without it.', [
                'exception_class' => $exception::class,
            ]);

            return [];
        }
    }

    /**
     * Brand whose bundled logo is shown next to the point, from the point's own network (K13).
     *
     * @param CustomerPickupPoint $point point returned by pointsOf()
     *
     * @return CarrierBrand|null null when the order's channel leaves carrier logos off or the network has no logo
     */
    public function brandOf(CustomerPickupPoint $point): ?CarrierBrand
    {
        return $point->carrierLogoShown ? CarrierBrand::forServiceCode($point->point->getProvider()) : null;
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
