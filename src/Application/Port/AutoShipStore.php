<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\DueAutoShip;

/**
 * Port of the "which Sylius shipments are due for the automatic ship" query (ADR-0034).
 *
 * Application layer. The Doctrine adapter reads `polkurier_shipment`, the Sylius shipment, order and channel and the
 * channel's shipping defaults in one query; an in-memory twin backs the unit tests. Idempotency comes from the Sylius
 * shipment state, which leaves `ready` once shipped, so no log table is needed. The only write is markAttempted(): the
 * time of the last unsuccessful attempt, so that shipments which keep failing cannot block newer ones.
 *
 * Due means: the channel of the order has a rule (AutoShipRule) with a "since" date; the Sylius shipment is `ready`; a
 * Polkurier order of that shipment is `created` and not simulated; and its event happened at or after
 * AutoShipPolicy::eventSince() for that channel. The event is the order's resolution for AutoShipRule::Created (with at
 * least one waybill) and the last status change for the other rules, whose current status must be one of
 * AutoShipRule::triggerStatuses(). One entry per Sylius shipment, from its earliest qualifying order.
 *
 * Order of due(): never attempted shipments first, then the least recently attempted ones; within both, oldest event
 * first. The attempt time of a shipment is the latest one among its qualifying orders, so an order added after a failed
 * attempt does not make the shipment new again. Attempting never removes a shipment from the due ones.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface AutoShipStore
{
    /**
     * The shipments due now: never attempted first, then least recently attempted, each oldest event first.
     *
     * @param \DateTimeImmutable $now         current time
     * @param int                $limit       most entries to return, at least 1
     * @param string|null        $channelCode only orders of this channel; null = every channel
     *
     * @return list<DueAutoShip>
     *
     * @throws \Throwable when the database cannot be read
     */
    public function due(\DateTimeImmutable $now, int $limit, ?string $channelCode = null): array;

    /**
     * How many shipments are due now, by the rule of due(), for --dry-run.
     *
     * @param \DateTimeImmutable $now         current time
     * @param string|null        $channelCode only orders of this channel; null = every channel
     *
     * @throws \Throwable when the database cannot be read
     */
    public function countDue(\DateTimeImmutable $now, ?string $channelCode = null): int;

    /**
     * Whether one Sylius shipment is due now, by the rule of due(); used right after an admin action and to re-check
     * an entry of a run under the shipment lock.
     *
     * @param int                $shipmentId id of the Sylius shipment
     * @param \DateTimeImmutable $now        current time
     *
     * @return DueAutoShip|null the entry, or null when the shipment is not due
     *
     * @throws \Throwable when the database cannot be read
     */
    public function dueFor(int $shipmentId, \DateTimeImmutable $now): ?DueAutoShip;

    /**
     * Remembers that the automatic ship of one Sylius shipment did not succeed, which moves it behind the never
     * attempted ones in due(). Marks every `created` Polkurier order of the shipment; a shipment without one is left
     * as it is. Must work after a failed ship closed the entity manager.
     *
     * @param int                $shipmentId id of the Sylius shipment
     * @param \DateTimeImmutable $at         time of the attempt
     *
     * @throws \Throwable when the database cannot be written
     */
    public function markAttempted(int $shipmentId, \DateTimeImmutable $at): void;
}
