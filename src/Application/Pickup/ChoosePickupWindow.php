<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Application\Draft\DraftOverrides;
use Polkurier\SyliusPlugin\Application\Draft\InvalidDraftEditException;
use Polkurier\SyliusPlugin\Application\Draft\PickupOverride;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;

/**
 * Stores the admin's courier pickup choice with the draft (ADR-0011 P10).
 *
 * The day and window must be among the windows fetched for the draft's current query (read from the cache
 * by AvailablePickupWindows), so a tampered POST cannot store a day the API never offered; "no courier"
 * needs a service that allows it. The choice is bound to the query with PickupFingerprint and stored next
 * to the admin's other overrides (including the recipient point), which are kept.
 *
 * @internal
 */
final class ChoosePickupWindow
{
    public function __construct(
        private readonly ShipmentDraftStore $store,
        private readonly AvailablePickupWindows $available,
    ) {
    }

    /**
     * Checks the choice and stores it with the draft's other overrides.
     *
     * "No courier" stores no day: date and hours are not sent then. A day needs both hours or none, a
     * window when the carrier list requires hours, and must be offered by the cached windows of the
     * draft's current query (exactly that window when hours are given).
     *
     * @param ShipmentDraft $draft           current draft (with the stored overrides) the choice was made on
     * @param string        $channelCode     channel of the order
     * @param PickupChoice  $choice          submitted choice; no date and no "no courier" flag clears the pickup
     * @param int|null      $expectedVersion version the admin edited; null when no draft was stored yet
     *
     * @return int the new draft version
     *
     * @throws InvalidDraftEditException when the day or window was not offered, or "no courier" is not available (field `pickup`)
     * @throws DraftConflictException    when the stored version differs
     */
    public function __invoke(ShipmentDraft $draft, string $channelCode, PickupChoice $choice, ?int $expectedVersion): int
    {
        $overrides = $draft->stored?->overrides ?? new DraftOverrides();

        return $this->store->save(
            $draft->shipmentId,
            $overrides->withPickup($this->pickup($draft, $channelCode, $choice)),
            $expectedVersion,
        );
    }

    /**
     * @throws InvalidDraftEditException when the choice is not allowed or not offered
     */
    private function pickup(ShipmentDraft $draft, string $channelCode, PickupChoice $choice): ?PickupOverride
    {
        $rules = $draft->pickupRules;
        if (true === $choice->noCourierOrder) {
            if ($rules->reported && !$rules->noCourierOrderAvailable) {
                throw new InvalidDraftEditException('pickup');
            }

            return new PickupOverride(true);
        }
        if (null === $choice->date) {
            if (null !== $choice->timeFrom || null !== $choice->timeTo) {
                throw new InvalidDraftEditException('pickup');
            }

            return null === $choice->noCourierOrder ? null : new PickupOverride($choice->noCourierOrder);
        }

        $hasHours = null !== $choice->timeFrom || null !== $choice->timeTo;
        if (($hasHours && (null === $choice->timeFrom || null === $choice->timeTo)) || ($rules->hoursRequired && !$hasHours)) {
            throw new InvalidDraftEditException('pickup');
        }
        $windows = $this->available->forDraft($draft, $channelCode);
        if (null === $windows || !$windows->offers($choice->date, $choice->timeFrom, $choice->timeTo)) {
            throw new InvalidDraftEditException('pickup');
        }

        // A chosen day means a courier is ordered; left null, a carrier default of "no courier order"
        // would make the draft ignore the day.
        return new PickupOverride(
            false,
            $choice->date,
            $choice->timeFrom,
            $choice->timeTo,
            PickupFingerprint::of(PickupWindowQuery::fromRequest($draft->request)),
        );
    }
}
