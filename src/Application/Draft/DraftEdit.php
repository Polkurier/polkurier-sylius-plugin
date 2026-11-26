<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;

/**
 * The admin's draft edit form as submitted, before it becomes stored DraftOverrides (P6).
 *
 * Same "null = computed value" rule as DraftOverrides. The recipient holds the submitted recipient fields
 * (ADR-0014 W3): the form always submits all of them, the street as its split (W2b-3); a null recipient means
 * inherit, i.e. no override. SaveShipmentDraft compares every
 * field with the order recipient (the street part by part with the parser output of the order street) and binds
 * only the differing fields to the current order data with RecipientFingerprint. The cash on delivery is always submitted too, switched on or off;
 * SaveShipmentDraft stores it only when it differs from the payment method mapping or carries a typed
 * amount or a chosen bank account, which must belong to the order's channel. The
 * insurance follows DraftOverrides too: null inherits the channel default, 0 is explicitly none (P9).
 * The label address too: null inherits the channel default, CoverAddressOverride::none() sends none (P11a).
 * The additional services too: null inherits the channel defaults, [] sends none (P13 S2).
 * The carrier fields (P13 S3) are the non-empty values entered, field name => value.
 * The service (ADR-0014 W6) is the chosen service code; null keeps the shipping method mapping's service, and so does the
 * mapping's own code (SaveShipmentDraft stores null then, W6-D2).
 *
 * @internal
 */
final class DraftEdit
{
    public function __construct(
        public readonly ?int $senderId = null,
        public readonly ?ShipmentType $shipmentType = null,
        /** @var list<ParcelOverride>|null every submitted parcel row in order (ADR-0014 W5); null = inherit */
        public readonly ?array $parcels = null,
        public readonly ?string $description = null,
        public readonly ?RecipientEdit $recipient = null,
        public readonly ?CodOverride $cod = null,
        public readonly ?int $insuranceMinor = null,
        public readonly ?CoverAddressOverride $coverAddress = null,
        /** @var list<AdditionalService>|null */
        public readonly ?array $additionalServices = null,
        /** @var array<string, string> */
        public readonly array $additionalFields = [],
        public readonly ?string $serviceCode = null,
    ) {
    }
}
