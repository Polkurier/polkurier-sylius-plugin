<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * What the admin confirmed on the "create order in Polkurier" page (R6, ADR-0013, ADR-0014 D2, SEC-2).
 *
 * Carries the posted inputs of the confirmation form from CreateShipmentAction to the CreateShipment use
 * case, which compares them with the state it reads inside the shipment lock: the request fingerprint
 * (RequestSnapshot::fingerprint()), the target key of transport and account (ConfirmationTarget::key()) and
 * the acknowledgements that a shipment already marked as shipped was not sent another way and that an unpaid order
 * goes without cash on delivery, and (ADR-0024) the key of the live orders an additional order was confirmed against
 * (AdditionalOrdersKey::of()). The values are untrusted form input; only comparisons are made with them.
 *
 * @internal
 */
final class CreateShipmentConfirmation
{
    /**
     * @param string $fingerprint         RequestSnapshot::fingerprint() of the request shown on the page
     * @param string $target              ConfirmationTarget::key() of the account shown on the page
     * @param bool   $shippedAcknowledged the admin ticked "the parcel was not sent another way" (D2)
     * @param bool   $noCodAcknowledged   the admin ticked "the courier collects nothing" for an unpaid order without
     *                                    cash on delivery (ADR-0013 change 2026-11-27); false when the field was absent
     * @param string $additionalOrdersKey AdditionalOrdersKey::of() of the live detached orders listed on the page (ADR-0024
     *                                    H8); '' when the page listed none
     */
    public function __construct(
        public readonly string $fingerprint,
        public readonly string $target,
        public readonly bool $shippedAcknowledged,
        public readonly bool $noCodAcknowledged = false,
        public readonly string $additionalOrdersKey = '',
    ) {
    }
}
