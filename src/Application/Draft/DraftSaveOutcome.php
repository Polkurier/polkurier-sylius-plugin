<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * How saving the shipment draft form ended (ADR-0014 W2b-3).
 *
 * Returned by SaveShipmentDraft to the admin adapter, which picks the flash message and the next step from it.
 * A draft is stored only while it overrides something or holds a pickup or a recipient point: an edit that leaves
 * a stored draft with nothing of that discards it, the same way "Restore" of its last section does.
 *
 * @internal
 */
enum DraftSaveOutcome: string
{
    /** The edit matches what is stored (or overrides nothing on an unstored draft); nothing was written. */
    case Unchanged = 'unchanged';

    /** The overrides were stored under a new version. */
    case Saved = 'saved';

    /** The edit removed the last override of a stored draft; the draft was deleted. */
    case Discarded = 'discarded';

    /** True when the stored draft changed (saved or deleted). */
    public function changed(): bool
    {
        return self::Unchanged !== $this;
    }
}
