<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

/**
 * Whether one account of a channel can ship a mapped service, according to its stored carrier list
 * snapshot (ADR-0008, decision 9). Derived on every read and never stored, so a refreshed snapshot
 * or a corrected PointServiceRegistry changes it at once.
 *
 * @internal
 */
enum ServiceAvailability: string
{
    /** The account offers the service with a required recipient point. */
    case Ok = 'ok';

    /** The account's snapshot does not contain the service. */
    case ServiceUnavailable = 'service_unavailable';

    /** The account offers the service, but not as a delivery to a recipient pickup point. */
    case NoRecipientPoint = 'no_recipient_point';

    /**
     * A courier mapping (ADR-0011 P8) whose service the account now lists with a required recipient
     * point: the shop would not ask for a point, so the mapping must be changed.
     */
    case RecipientPointRequired = 'recipient_point_required';

    /** No snapshot for the account (never fetched, profile missing, or the cache was cleared). */
    case Unverified = 'unverified';

    public function translationKey(): string
    {
        return 'polkurier_sylius.service_availability.' . $this->value;
    }
}
