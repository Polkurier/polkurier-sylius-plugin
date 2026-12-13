<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\OrderList;

/**
 * Where the quick action of the order list leads for one shipment (ADR-0026). Every target opens the same page, the
 * plugin's shipment page (`polkurier_sylius_admin_shipment_draft_show`), which itself shows the draft, the order or the
 * blocked state; the kind only decides the icon colour and the tooltip.
 *
 * @internal
 */
enum OrderListTargetKind: string
{
    /** No Polkurier order yet: an editable draft (the row may not exist yet). */
    case Draft = 'draft';

    /** Draft of an additional parcel next to live detached orders (ADR-0024). */
    case AdditionalDraft = 'additional_draft';

    /** The active row holds an order past the draft: submitting, created, unknown, cancelling or cancel_unknown. */
    case Order = 'order';

    /** The active row is past the draft but in a state this version cannot read; a new order is blocked. */
    case Blocked = 'blocked';
}
