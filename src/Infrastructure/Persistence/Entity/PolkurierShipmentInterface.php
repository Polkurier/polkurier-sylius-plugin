<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;

/**
 * The Polkurier shipment of one Sylius shipment (table polkurier_shipment, ADR-0011 D3, P6). Registered
 * as the Sylius resource "polkurier_sylius.polkurier_shipment".
 *
 * In state `draft` the row stores only what the admin changed against the draft computed from the
 * order: every override column is nullable and null means "keep the computed value". R6 adds the
 * states after `draft` (submitting, created, unknown); R6b adds cancelling, cancel_unknown and the
 * inactive `cancelled` history rows.
 *
 * @internal
 */
interface PolkurierShipmentInterface extends ResourceInterface, TimestampableInterface
{
    public const COVER_ADDRESS_NONE = 'none';

    public const COVER_ADDRESS_CHOSEN = 'chosen';

    public const STATE_DRAFT = 'draft';

    /** Intent recorded, `create_order` in flight (R6); stale after ShipmentRecord::STALE_AFTER_SECONDS. */
    public const STATE_SUBMITTING = 'submitting';

    /** Order number known (R6). */
    public const STATE_CREATED = 'created';

    /** Outcome not established; the order may exist, so a new attempt is blocked (R6). */
    public const STATE_UNKNOWN = 'unknown';

    /** Cancellation intent recorded, `cancel_order` in flight (R6b); stale after ShipmentRecord::STALE_AFTER_SECONDS. */
    public const STATE_CANCELLING = 'cancelling';

    /** `cancel_order` may have cancelled the order; a check or the admin's resolution decides (R6b). */
    public const STATE_CANCEL_UNKNOWN = 'cancel_unknown';

    /** Inactive history row (marker NULL) of a cancelled order, without its frozen request (R6b). */
    public const STATE_CANCELLED = 'cancelled';

    public function getShipment(): ?ShipmentInterface;

    /**
     * @throws \LogicException when a saved row would move to another shipment
     */
    public function setShipment(ShipmentInterface $shipment): void;

    public function getState(): string;

    /** Whether this row is the one active row of its Sylius shipment (unique per shipment). */
    public function isActive(): bool;

    /** Marks the row active (marker 1) or inactive (marker NULL, so MySQL allows many inactive rows). */
    public function setActive(bool $active): void;

    /** Optimistic-lock version maintained by Doctrine; null before the first flush. */
    public function getVersion(): ?int;

    /** Sender chosen by the admin; null = the channel default (also after the sender was deleted). */
    public function getSender(): ?SenderInterface;

    public function setSender(?SenderInterface $sender): void;

    public function getShipmentType(): ?string;

    public function setShipmentType(?string $shipmentType): void;

    /**
     * The whole parcel override as a versioned document (ADR-0014 W5-D8: `{"v":1,"rows":[...]}`); null = no override.
     *
     * @return array<string, mixed>|null
     */
    public function getParcels(): ?array;

    /**
     * @param array<string, mixed>|null $parcels
     */
    public function setParcels(?array $parcels): void;

    public function getDescription(): ?string;

    public function setDescription(?string $description): void;

    /**
     * Recipient fields changed by the admin (ADR-0014 W3), as the sparse JSON document written by the draft store
     * (contains personal data); null = the recipient of the order.
     *
     * @return array<string, mixed>|null
     */
    public function getRecipientOverride(): ?array;

    /**
     * @param array<string, mixed>|null $recipientOverride
     */
    public function setRecipientOverride(?array $recipientOverride): void;

    /** Fingerprint of the order recipient data the recipient override was made for; null when there is no override. */
    public function getRecipientFingerprint(): ?string;

    public function setRecipientFingerprint(?string $recipientFingerprint): void;

    /** Cash on delivery override: null = follow the payment method mapping, true/false = the admin's choice (P7). */
    public function getCodEnabled(): ?bool;

    /** Amount in grosze typed by the admin; null = the order total. */
    public function getCodAmountMinor(): ?int;

    /** Payout account chosen by the admin; null = the channel default (also after the account was deleted). */
    public function getCodBankAccount(): ?BankAccountInterface;

    /** Settlement term code (CodSettlement value) chosen by the admin; null = the default term. Kept as a string so an unknown stored code cannot break hydration. */
    public function getCodSettlement(): ?string;

    /** Return method code (CodReturn value) chosen by the admin; null = the default method. Kept as a string so an unknown stored code cannot break hydration. */
    public function getCodReturn(): ?string;

    /** Sets the cash on delivery override as a whole; a null $enabled clears all five columns. */
    public function setCod(?bool $enabled, ?int $amountMinor, ?BankAccountInterface $bankAccount, ?string $codSettlement = null, ?string $codReturn = null): void;

    /** Declared value in grosze; null = not insured. */
    public function getInsuranceMinor(): ?int;

    public function setInsuranceMinor(?int $insuranceMinor): void;

    /** Chosen courier pickup day; null = none chosen. */
    public function getPickupDate(): ?\DateTimeImmutable;

    public function setPickupDate(?\DateTimeImmutable $pickupDate): void;

    /** Chosen pickup window start `H:i`; null without hours. */
    public function getPickupTimeFrom(): ?string;

    public function setPickupTimeFrom(?string $pickupTimeFrom): void;

    /** Chosen pickup window end `H:i`; null without hours. */
    public function getPickupTimeTo(): ?string;

    public function setPickupTimeTo(?string $pickupTimeTo): void;

    /** PickupFingerprint of the request the day was chosen for; binds the choice to it. */
    public function getPickupFingerprint(): ?string;

    public function setPickupFingerprint(?string $pickupFingerprint): void;

    /** True = no courier is ordered, false = order one, null = the service's default. */
    public function getNoCourierOrder(): ?bool;

    public function setNoCourierOrder(?bool $noCourierOrder): void;

    /**
     * Recipient pickup point confirmed by the admin (ADR-0011 P11), as the JSON snapshot written by the
     * draft store; null = the point the customer chose.
     *
     * @return array<string, mixed>|null
     */
    public function getRecipientPoint(): ?array;

    /**
     * @param array<string, mixed>|null $recipientPoint
     */
    public function setRecipientPoint(?array $recipientPoint): void;

    /**
     * Label address choice of the draft (ADR-0011 P11a): null inherits the channel default,
     * COVER_ADDRESS_NONE sends none, COVER_ADDRESS_CHOSEN sends getCoverAddress(). The mode stays when
     * the chosen template is deleted (the foreign key sets the template to null), so the draft can
     * report it instead of silently changing what is printed on the label.
     */
    public function getCoverAddressMode(): ?string;

    public function getCoverAddress(): ?CoverAddressInterface;

    /** The template is kept only with COVER_ADDRESS_CHOSEN. */
    public function setCoverAddress(?string $mode, ?CoverAddressInterface $coverAddress): void;

    /**
     * Additional services chosen for the draft (ADR-0011 P13 S2) as `create_order.courierservice` codes:
     * null inherits the channel's default services, [] orders none.
     *
     * @return list<string>|null
     */
    public function getCourierServices(): ?array;

    /**
     * @param list<string>|null $codes
     */
    public function setCourierServices(?array $codes): void;

    /**
     * Carrier fields (`create_order.additional_fields`) entered by the admin for the draft (ADR-0011 P13 S3),
     * as field name => value; null when none were entered.
     *
     * @return array<string, string>|null
     */
    public function getAdditionalFields(): ?array;

    /**
     * @param array<string, string>|null $fields an empty map is stored as null
     */
    public function setAdditionalFields(?array $fields): void;

    /**
     * Polkurier service code the admin chose instead of the shipping method mapping's (ADR-0014 W6-D1); null = the
     * mapping's service. A draft column, unlike the submission column getServiceCode().
     */
    public function getServiceOverride(): ?string;

    public function setServiceOverride(?string $serviceCode): void;

    /*
     * Submission columns (ADR-0013 R6). They are written by DoctrineShipmentSubmissionStore through DBAL,
     * so there are no setters; all are null while the row is a draft.
     */

    /**
     * Environment (`sandbox` or `production`) the order request went to; null for a draft.
     */
    public function getEnvironment(): ?string;

    /**
     * Cleaned API text of the last create_order refusal (ADR-0029), at most 300 characters; set when the attempt returned
     * to draft or became unknown, cleared by the next claim or success, kept by a release. Recipient-class data.
     */
    public function getRefusalText(): ?string;

    /**
     * Pickup point the order was sent to (ADR-0035 K17): network, id, name and address, in the shape of SentPointJson;
     * null for a draft, for a courier service and for an order sent before the column existed (unless backfilled).
     * Written through DBAL by the claim, so the entity only reads it.
     *
     * @return array<string, mixed>|null
     */
    public function getSentPoint(): ?array;

    /**
     * Polkurier service code sent.
     */
    public function getServiceCode(): ?string;

    /**
     * Frozen request of the last attempt (RequestSnapshot::of(), IBAN masked); null for a draft.
     *
     * @return array<string, mixed>|null
     */
    public function getRequestSnapshot(): ?array;

    /**
     * Fingerprint of the request sent.
     */
    public function getRequestFingerprint(): ?string;

    /**
     * `external_application_id` of the last attempt.
     */
    public function getExternalApplicationId(): ?string;

    /**
     * `external_order_id` of the last attempt; unique across the table.
     */
    public function getExternalOrderId(): ?string;

    /**
     * Correlation id of the last attempt, also present in logs.
     */
    public function getCorrelationId(): ?string;

    /**
     * Polkurier order number; set once the order is created.
     */
    public function getOrderNumber(): ?string;

    /**
     * Waybill numbers of the created order.
     *
     * @return list<string>|null
     */
    public function getWaybills(): ?array;

    /**
     * https track-and-trace URL of the created order.
     */
    public function getTrackingUrl(): ?string;

    /**
     * `shipment_code` of the created order.
     */
    public function getShipmentCode(): ?string;

    /**
     * GLS `consignid` of the created order.
     */
    public function getConsignId(): ?string;

    /**
     * Net price in grosze from the create_order answer.
     */
    public function getNetPriceMinor(): ?int;

    /**
     * Gross price in grosze from the create_order answer.
     */
    public function getGrossPriceMinor(): ?int;

    /**
     * Amount still to pay in grosze.
     */
    public function getUnpaidAmountMinor(): ?int;

    /**
     * The API `is_paid` flag; null when unknown.
     */
    public function isPaid(): ?bool;

    /**
     * Whether the mock transport produced the order; null for a draft.
     */
    public function getSimulated(): ?bool;

    /**
     * When the last attempt was claimed.
     */
    public function getSubmittedAt(): ?\DateTimeImmutable;

    /**
     * When the outcome of the last attempt was recorded.
     */
    public function getResolvedAt(): ?\DateTimeImmutable;

    /**
     * When the last cancellation intent was recorded; set while `cancelling` or `cancel_unknown` and kept on
     * `cancelled` history rows (R6b).
     */
    public function getCancelRequestedAt(): ?\DateTimeImmutable;

    /**
     * When the cancellation was recorded; set on `cancelled` history rows only (R6b).
     */
    public function getCancelledAt(): ?\DateTimeImmutable;

    /**
     * Raw `status_code` of the last successful status reading, also one the plugin does not know (R8).
     */
    public function getPolkurierStatusCode(): ?string;

    /**
     * When the carrier status of the last reading was set, as the API reported it (R8).
     */
    public function getPolkurierStatusDate(): ?\DateTimeImmutable;

    /**
     * Delivery time of the last reading, as the API reported it (R8).
     */
    public function getDeliveredAt(): ?\DateTimeImmutable;

    /**
     * Last successful status reading (R8).
     */
    public function getStatusCheckedAt(): ?\DateTimeImmutable;

    /**
     * When a reading first saw the current status code (R8).
     */
    public function getStatusChangedAt(): ?\DateTimeImmutable;

    /**
     * Next automatic status check; null when none is planned (R8).
     */
    public function getStatusNextCheckAt(): ?\DateTimeImmutable;

    /**
     * Failed status checks in a row since the last successful reading (R8).
     */
    public function getStatusFailures(): int;

    /**
     * Category of the last failed status check (StatusCheckFailure value), while failures are counted (R8).
     */
    public function getStatusError(): ?string;
}
