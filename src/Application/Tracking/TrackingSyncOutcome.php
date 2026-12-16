<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

/**
 * What one "copy the waybill to Sylius" run ended with (R6 S4, ADR-0013 F1–F13).
 *
 * Written, AlreadySet, KeptOther and NotEligible mirror TrackingWrite. The others mean the writer was not
 * called: NotCreated (no readable `created` Polkurier row), Simulated (a mock order never reaches the
 * tracking code, F7), NoWaybill (the order has no waybill yet), Busy (another action holds the shipment
 * lock), Failed (the write threw; the Polkurier order itself is unaffected) and Secondary (ADR-0024 H10: an older
 * live, non-simulated order of the same shipment has a waybill, so Sylius keeps that number; the panel shows this one).
 * Replaced: the field held the waybill of a cancelled order of the same shipment and now holds this one (ADR-0013,
 * annex 2026-12-15 J1, J9).
 *
 * @internal
 */
enum TrackingSyncOutcome: string
{
    case Written = 'written';
    case AlreadySet = 'already_set';
    case KeptOther = 'kept_other';
    case NotEligible = 'not_eligible';
    case NotCreated = 'not_created';
    case Simulated = 'simulated';
    case NoWaybill = 'no_waybill';
    case Busy = 'busy';
    case Failed = 'failed';
    case Secondary = 'secondary';
    case Replaced = 'replaced';

    /** Maps a writer result onto the sync outcome of the same name. */
    public static function fromWrite(TrackingWrite $write): self
    {
        return match ($write) {
            TrackingWrite::Written => self::Written,
            TrackingWrite::AlreadySet => self::AlreadySet,
            TrackingWrite::KeptOther => self::KeptOther,
            TrackingWrite::NotEligible => self::NotEligible,
        };
    }

    /** True when the admin should be told by a flash message (F12): another number kept, or a failure. */
    public function needsAttention(): bool
    {
        return self::KeptOther === $this || self::Failed === $this || self::Busy === $this;
    }

    /**
     * True when the admin is told by a flash after a create, reconciliation or status refresh: every outcome that needs
     * attention, and a replaced waybill of a cancelled order, which changes what Sylius shows (J9) without being a problem.
     */
    public function isAnnounced(): bool
    {
        return self::Replaced === $this || $this->needsAttention();
    }
}
