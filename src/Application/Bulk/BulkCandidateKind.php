<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

/**
 * How one shipment row on the bulk review page may be treated (ADR-0028 K6, K7, K8).
 *
 * The result of BulkCandidateRule: the review page renders a checkbox, a link to the draft or a status from it,
 * and the run policy only ever takes rows the admin selected from the selectable kinds.
 *
 * @internal
 */
enum BulkCandidateKind
{
    /** Sendable without any warning: selectable and pre-checked. */
    case Ready;

    /** Sendable, but the draft carries warnings: selectable, unchecked by default so the admin chooses knowingly (K6). */
    case ReadyWithWarnings;

    /** The draft has errors: shown with its problems and a link to the draft, never blocks other rows (K8). */
    case Incomplete;

    /**
     * Needs an acknowledgement only the single confirm page gives (K7): unpaid without cash on delivery, a shipment
     * already shipped or an order fulfilled in Sylius, or live additional orders beside this one (ADR-0024).
     */
    case SingleOnly;

    /** A Polkurier order exists (state created): eligible for bulk labels, not for creation. */
    case Created;

    /** A submission or cancellation is in flight or unresolved (submitting, unknown, cancelling, cancel_unknown). */
    case Pending;

    /** Nothing to do in bulk: the Sylius states close the draft, or no Polkurier service is mapped. */
    case NotApplicable;

    /** Whether the admin may tick the row for bulk creation. */
    public function isSelectable(): bool
    {
        return self::Ready === $this || self::ReadyWithWarnings === $this;
    }

    /** Whether the row is ticked by default: only the ones without warnings (K6). */
    public function isPreselected(): bool
    {
        return self::Ready === $this;
    }
}
