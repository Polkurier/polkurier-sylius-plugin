<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * A part of the shipment draft that the admin can change in the draft form and restore on its own
 * (ADR-0014 D10, W2b).
 *
 * Each case groups the DraftOverrides fields that one card (or sub-card) of the draft page edits; the
 * values are the page's `data-polkurier-draft-section` markers, so the admin adapter can take a section
 * from a request and the page can mark it as changed. The courier pickup and the recipient pickup point
 * are not listed: they have their own actions (ChoosePickupWindow, OverrideRecipientPoint) and their own
 * way back, and DraftOverrides::without() keeps them.
 *
 * @internal
 */
enum DraftSection: string
{
    case Sender = 'sender';
    case Recipient = 'recipient';
    case Parcel = 'parcel';
    case Description = 'description';

    /** The Polkurier service chosen instead of the shipping method mapping's (ADR-0014 W6-D1). */
    case Service = 'service';

    case AdditionalServices = 'additional_services';
    case AdditionalFields = 'additional_fields';
    case Cod = 'cod';
    case Insurance = 'insurance';
    case CoverAddress = 'cover_address';
}
