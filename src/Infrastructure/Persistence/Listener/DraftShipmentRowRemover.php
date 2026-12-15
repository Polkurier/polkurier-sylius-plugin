<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Listener;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentAttemptInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;
use Sylius\Component\Core\Model\ShipmentInterface;

/**
 * Doctrine onFlush listener that lets a Sylius shipment (or an order cascading to it) be deleted through the ORM
 * when the plugin holds nothing but an untouched draft for it (audit DB-02).
 *
 * polkurier_shipment.shipment_id and polkurier_shipment_attempt.shipment_id refer to sylius_shipment with
 * ON DELETE RESTRICT (ADR-0013 D9): the trace of a Polkurier order is evidence that must never be lost silently.
 * The key cannot tell a draft from a created order, so without this listener even a bare draft blocked the
 * deletion. In the flush that deletes shipments, the listener schedules the removal of the polkurier_shipment row
 * of every such shipment that has exactly one row, in state "draft", and no attempt row at all. The unit of work
 * deletes that row in the flush transaction before the shipment (the row depends on it). Everything else (created,
 * cancelled or history rows, any attempt) is left alone, so the key still refuses the deletion and the whole flush
 * rolls back.
 *
 * A concurrent claim() that turns the draft into an order inserts its create_order attempt in the same transaction,
 * so the attempt key refuses the shipment deletion and the flush rolls back with the row intact: a race can fail
 * the deletion, never lose a trace.
 *
 * Only ORM deletions pass here. Raw SQL or DBAL deletes of sylius_shipment bypass the listener and keep failing on
 * the key until the draft rows are deleted first (see the README).
 *
 * @internal
 */
final class DraftShipmentRowRemover
{
    /**
     * Schedules the deletion of the bare draft rows of the Sylius shipments deleted by this flush. Runs no SQL when
     * the flush deletes no shipment, and one SELECT otherwise.
     */
    public function onFlush(OnFlushEventArgs $event): void
    {
        $entityManager = $event->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();

        $shipmentIds = [];
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof ShipmentInterface && null !== $entity->getId()) {
                $shipmentIds[] = (int) $entity->getId();
            }
        }

        if ([] === $shipmentIds) {
            return;
        }

        /** @var list<PolkurierShipmentInterface> $drafts */
        $drafts = $entityManager->createQuery(sprintf(
            'SELECT candidate FROM %1$s candidate
             WHERE IDENTITY(candidate.shipment) IN (:shipments)
               AND candidate.state = :draft
               AND NOT EXISTS (SELECT other.id FROM %1$s other WHERE other.shipment = candidate.shipment AND other.id <> candidate.id)
               AND NOT EXISTS (SELECT attempt.id FROM %2$s attempt WHERE attempt.shipment = candidate.shipment)',
            PolkurierShipmentInterface::class,
            PolkurierShipmentAttemptInterface::class,
        ))
            ->setParameter('shipments', $shipmentIds, ArrayParameterType::INTEGER)
            ->setParameter('draft', PolkurierShipmentInterface::STATE_DRAFT)
            ->getResult();

        foreach ($drafts as $draft) {
            $entityManager->remove($draft);
        }
    }
}
