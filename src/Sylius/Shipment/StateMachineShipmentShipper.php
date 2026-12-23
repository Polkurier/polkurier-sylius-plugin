<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shipment;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\Port\Exception\ShipperUnusable;
use Polkurier\SyliusPlugin\Application\Port\SyliusShipmentShipper;
use Polkurier\SyliusPlugin\Application\Tracking\ResolveTrackingWaybill;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\CoreBundle\Mailer\ShipmentEmailManagerInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Shipping\ShipmentTransitions;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * SyliusShipmentShipper over the Sylius state machine abstraction and the Sylius shipment e-mail manager (ADR-0034).
 *
 * Sylius adapter behind ApplyShipRule; the only place the plugin changes a Sylius state, and only through `can()` and
 * `apply()` of `sylius_shipment.ship` (invariant 1), so the order shipping state and `fulfilled` follow from the Sylius
 * cascade and every listener of the shop runs as for the admin "Ship" button. In one transaction it reads the
 * shipment and then its order, each under a row lock (`SELECT ... FOR UPDATE`). The locking read of the shipment is the
 * first read of the transaction, so neither a stale entity of a long cron process nor a snapshot taken before the lock
 * decides (invariant 6); a payment change that is written but not committed yet is waited for. It then fills an empty tracking code with the Polkurier waybill on any state machine adapter (invariant
 * 8; on the default adapter ShipTrackingListener then finds it filled), applies the transition and flushes.
 *
 * A failure rolls the transaction back and clears the entity manager, so a half-applied transition cannot join a later
 * flush; a failure that closed the manager is reported as ShipperUnusable (invariant 7). The confirmation e-mail is the
 * one the admin button sends (`ShipmentEmailManagerInterface::sendConfirmationEmail`), called by the use case only after
 * the commit. Collaborates with the Sylius shipment repository, the ORM entity manager and ResolveTrackingWaybill.
 *
 * @internal
 */
final class StateMachineShipmentShipper implements SyliusShipmentShipper
{
    /**
     * @param RepositoryInterface<ShipmentInterface> $shipments
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RepositoryInterface $shipments,
        private readonly StateMachineInterface $stateMachine,
        private readonly ShipmentEmailManagerInterface $emailManager,
        private readonly ResolveTrackingWaybill $resolveWaybill,
    ) {
    }

    public function ship(int $shipmentId): bool
    {
        if (!$this->entityManager->isOpen()) {
            throw new ShipperUnusable('The entity manager is closed.');
        }

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            // Locks and refreshes a managed entity too; a plain find() first would fix the snapshot before the lock.
            $shipment = $this->entityManager->find($this->shipments->getClassName(), $shipmentId, LockMode::PESSIMISTIC_WRITE);
            if (!$shipment instanceof ShipmentInterface) {
                $connection->rollBack();

                return false;
            }

            $order = $shipment->getOrder();
            if (null !== $order) {
                $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);
            }

            if (!$this->stateMachine->can($shipment, ShipmentTransitions::GRAPH, ShipmentTransitions::TRANSITION_SHIP)) {
                $connection->rollBack();

                return false;
            }

            if ('' === trim((string) $shipment->getTracking())) {
                $waybill = ($this->resolveWaybill)($shipmentId);
                if (null !== $waybill) {
                    $shipment->setTracking($waybill);
                }
            }

            $this->stateMachine->apply($shipment, ShipmentTransitions::GRAPH, ShipmentTransitions::TRANSITION_SHIP);
            $this->entityManager->flush();
            $connection->commit();

            return true;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if (!$this->entityManager->isOpen()) {
                throw new ShipperUnusable('The entity manager was closed by a failed ship.', 0, $exception);
            }
            $this->entityManager->clear();

            throw $exception;
        }
    }

    public function sendShippedEmail(int $shipmentId): void
    {
        $shipment = $this->shipments->find($shipmentId);
        if (!$shipment instanceof ShipmentInterface) {
            throw new \RuntimeException('The shipment no longer exists.');
        }

        $this->emailManager->sendConfirmationEmail($shipment);
    }
}
