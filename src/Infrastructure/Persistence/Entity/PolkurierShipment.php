<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent Polkurier shipment of a Sylius shipment (table polkurier_shipment, ADR-0011 D3, P6).
 *
 * Holds the admin's draft overrides as plain nullable columns and the Doctrine version used as the
 * optimistic lock. A separate table with a foreign key to sylius_shipment, so the plugin does not
 * override the Sylius Shipment model of the shop. The foreign key is ON DELETE RESTRICT (ADR-0013 D9), so
 * the trace of a created order is not lost with its Sylius shipment.
 * The `activeMarker` (1 or NULL) with a unique index allows one active row per Sylius shipment.
 *
 * The submission columns (R6) and the cancellation columns (R6b) are written by
 * DoctrineShipmentSubmissionStore; the entity only exposes them.
 * Written through DoctrineShipmentDraftStore (conditional SQL, so a lost race never closes the entity
 * manager) and mapped to the application layer there; the entity is the schema and resource definition.
 *
 * @internal
 */
class PolkurierShipment implements PolkurierShipmentInterface
{
    use TimestampableTrait;

    private ?int $id = null;

    private ?ShipmentInterface $shipment = null;

    private string $state = self::STATE_DRAFT;

    private ?bool $activeMarker = true;

    private ?int $version = null;

    private ?SenderInterface $sender = null;

    private ?string $shipmentType = null;

    /** @var array<string, mixed>|null */
    private ?array $parcels = null;

    private ?string $description = null;

    /** @var array<string, mixed>|null */
    private ?array $recipientOverride = null;

    private ?string $recipientFingerprint = null;

    private ?bool $codEnabled = null;

    private ?int $codAmountMinor = null;

    private ?string $codSettlement = null;

    private ?string $codReturn = null;

    private ?BankAccountInterface $codBankAccount = null;

    private ?int $insuranceMinor = null;

    private ?\DateTimeImmutable $pickupDate = null;

    private ?string $pickupTimeFrom = null;

    private ?string $pickupTimeTo = null;

    private ?string $pickupFingerprint = null;

    private ?bool $noCourierOrder = null;

    /** @var array<string, mixed>|null */
    private ?array $recipientPoint = null;

    private ?string $coverAddressMode = null;

    private ?CoverAddressInterface $coverAddress = null;

    /** @var list<string>|null */
    private ?array $courierServices = null;

    /** @var array<string, string>|null */
    private ?array $additionalFields = null;

    private ?string $serviceOverride = null;

    private ?string $environment = null;

    private ?string $serviceCode = null;

    /** @var array<string, mixed>|null */
    private ?array $requestSnapshot = null;

    private ?string $requestFingerprint = null;

    private ?string $refusalText = null;

    /** @var array<string, mixed>|null */
    private ?array $sentPoint = null;

    private ?string $externalApplicationId = null;

    private ?string $externalOrderId = null;

    private ?string $correlationId = null;

    private ?string $orderNumber = null;

    /** @var list<string>|null */
    private ?array $waybills = null;

    private ?string $trackingUrl = null;

    private ?string $shipmentCode = null;

    private ?string $consignId = null;

    private ?int $netPriceMinor = null;

    private ?int $grossPriceMinor = null;

    private ?int $unpaidAmountMinor = null;

    private ?bool $paid = null;

    private ?bool $simulated = null;

    private ?\DateTimeImmutable $submittedAt = null;

    private ?\DateTimeImmutable $resolvedAt = null;

    private ?\DateTimeImmutable $cancelRequestedAt = null;

    private ?\DateTimeImmutable $cancelledAt = null;

    private ?string $polkurierStatusCode = null;

    private ?\DateTimeImmutable $polkurierStatusDate = null;

    private ?\DateTimeImmutable $deliveredAt = null;

    private ?\DateTimeImmutable $statusCheckedAt = null;

    private ?\DateTimeImmutable $statusChangedAt = null;

    private ?\DateTimeImmutable $statusNextCheckAt = null;

    private int $statusFailures = 0;

    private ?string $statusError = null;

    private ?\DateTimeImmutable $autoShipAttemptedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getShipment(): ?ShipmentInterface
    {
        return $this->shipment;
    }

    public function setShipment(ShipmentInterface $shipment): void
    {
        if (null !== $this->id && null !== $this->shipment && $this->shipment !== $shipment) {
            throw new \LogicException('A Polkurier shipment cannot be moved to another Sylius shipment.');
        }

        $this->shipment = $shipment;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function isActive(): bool
    {
        return true === $this->activeMarker;
    }

    public function setActive(bool $active): void
    {
        $this->activeMarker = $active ? true : null;
    }

    public function getVersion(): ?int
    {
        return $this->version;
    }

    public function getSender(): ?SenderInterface
    {
        return $this->sender;
    }

    public function setSender(?SenderInterface $sender): void
    {
        $this->sender = $sender;
    }

    public function getShipmentType(): ?string
    {
        return $this->shipmentType;
    }

    public function setShipmentType(?string $shipmentType): void
    {
        $this->shipmentType = $shipmentType;
    }

    /** @return array<string, mixed>|null */
    public function getParcels(): ?array
    {
        return $this->parcels;
    }

    /** @param array<string, mixed>|null $parcels */
    public function setParcels(?array $parcels): void
    {
        $this->parcels = $parcels;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getRecipientOverride(): ?array
    {
        return $this->recipientOverride;
    }

    public function setRecipientOverride(?array $recipientOverride): void
    {
        $this->recipientOverride = $recipientOverride;
    }

    public function getRecipientFingerprint(): ?string
    {
        return $this->recipientFingerprint;
    }

    public function setRecipientFingerprint(?string $recipientFingerprint): void
    {
        $this->recipientFingerprint = $recipientFingerprint;
    }

    public function getCodEnabled(): ?bool
    {
        return $this->codEnabled;
    }

    public function getCodAmountMinor(): ?int
    {
        return $this->codAmountMinor;
    }

    public function getCodBankAccount(): ?BankAccountInterface
    {
        return $this->codBankAccount;
    }

    public function getCodSettlement(): ?string
    {
        return $this->codSettlement;
    }

    public function getCodReturn(): ?string
    {
        return $this->codReturn;
    }

    public function setCod(?bool $enabled, ?int $amountMinor, ?BankAccountInterface $bankAccount, ?string $codSettlement = null, ?string $codReturn = null): void
    {
        $this->codEnabled = $enabled;
        $this->codAmountMinor = null === $enabled ? null : $amountMinor;
        $this->codBankAccount = null === $enabled ? null : $bankAccount;
        $this->codSettlement = null === $enabled ? null : $codSettlement;
        $this->codReturn = null === $enabled ? null : $codReturn;
    }

    public function getInsuranceMinor(): ?int
    {
        return $this->insuranceMinor;
    }

    public function setInsuranceMinor(?int $insuranceMinor): void
    {
        $this->insuranceMinor = $insuranceMinor;
    }

    public function getPickupDate(): ?\DateTimeImmutable
    {
        return $this->pickupDate;
    }

    public function setPickupDate(?\DateTimeImmutable $pickupDate): void
    {
        $this->pickupDate = $pickupDate;
    }

    public function getPickupTimeFrom(): ?string
    {
        return $this->pickupTimeFrom;
    }

    public function setPickupTimeFrom(?string $pickupTimeFrom): void
    {
        $this->pickupTimeFrom = $pickupTimeFrom;
    }

    public function getPickupTimeTo(): ?string
    {
        return $this->pickupTimeTo;
    }

    public function setPickupTimeTo(?string $pickupTimeTo): void
    {
        $this->pickupTimeTo = $pickupTimeTo;
    }

    public function getPickupFingerprint(): ?string
    {
        return $this->pickupFingerprint;
    }

    public function setPickupFingerprint(?string $pickupFingerprint): void
    {
        $this->pickupFingerprint = $pickupFingerprint;
    }

    public function getNoCourierOrder(): ?bool
    {
        return $this->noCourierOrder;
    }

    public function setNoCourierOrder(?bool $noCourierOrder): void
    {
        $this->noCourierOrder = $noCourierOrder;
    }

    public function getRecipientPoint(): ?array
    {
        return $this->recipientPoint;
    }

    public function setRecipientPoint(?array $recipientPoint): void
    {
        $this->recipientPoint = $recipientPoint;
    }

    public function getCoverAddressMode(): ?string
    {
        return $this->coverAddressMode;
    }

    public function getCoverAddress(): ?CoverAddressInterface
    {
        return $this->coverAddress;
    }

    public function setCoverAddress(?string $mode, ?CoverAddressInterface $coverAddress): void
    {
        $this->coverAddressMode = $mode;
        $this->coverAddress = self::COVER_ADDRESS_CHOSEN === $mode ? $coverAddress : null;
    }

    public function getCourierServices(): ?array
    {
        return $this->courierServices;
    }

    public function setCourierServices(?array $codes): void
    {
        $this->courierServices = $codes;
    }

    public function getAdditionalFields(): ?array
    {
        return $this->additionalFields;
    }

    public function setAdditionalFields(?array $fields): void
    {
        $this->additionalFields = [] === $fields ? null : $fields;
    }

    public function getServiceOverride(): ?string
    {
        return $this->serviceOverride;
    }

    public function setServiceOverride(?string $serviceCode): void
    {
        $this->serviceOverride = $serviceCode;
    }

    public function getEnvironment(): ?string
    {
        return $this->environment;
    }

    public function getRefusalText(): ?string
    {
        return $this->refusalText;
    }

    public function getSentPoint(): ?array
    {
        return $this->sentPoint;
    }

    public function getServiceCode(): ?string
    {
        return $this->serviceCode;
    }

    public function getRequestSnapshot(): ?array
    {
        return $this->requestSnapshot;
    }

    public function getRequestFingerprint(): ?string
    {
        return $this->requestFingerprint;
    }

    public function getExternalApplicationId(): ?string
    {
        return $this->externalApplicationId;
    }

    public function getExternalOrderId(): ?string
    {
        return $this->externalOrderId;
    }

    public function getCorrelationId(): ?string
    {
        return $this->correlationId;
    }

    public function getOrderNumber(): ?string
    {
        return $this->orderNumber;
    }

    public function getWaybills(): ?array
    {
        return $this->waybills;
    }

    public function getTrackingUrl(): ?string
    {
        return $this->trackingUrl;
    }

    public function getShipmentCode(): ?string
    {
        return $this->shipmentCode;
    }

    public function getConsignId(): ?string
    {
        return $this->consignId;
    }

    public function getNetPriceMinor(): ?int
    {
        return $this->netPriceMinor;
    }

    public function getGrossPriceMinor(): ?int
    {
        return $this->grossPriceMinor;
    }

    public function getUnpaidAmountMinor(): ?int
    {
        return $this->unpaidAmountMinor;
    }

    public function isPaid(): ?bool
    {
        return $this->paid;
    }

    public function getSimulated(): ?bool
    {
        return $this->simulated;
    }

    public function getSubmittedAt(): ?\DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function getCancelRequestedAt(): ?\DateTimeImmutable
    {
        return $this->cancelRequestedAt;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function getPolkurierStatusCode(): ?string
    {
        return $this->polkurierStatusCode;
    }

    public function getPolkurierStatusDate(): ?\DateTimeImmutable
    {
        return $this->polkurierStatusDate;
    }

    public function getDeliveredAt(): ?\DateTimeImmutable
    {
        return $this->deliveredAt;
    }

    public function getStatusCheckedAt(): ?\DateTimeImmutable
    {
        return $this->statusCheckedAt;
    }

    public function getStatusChangedAt(): ?\DateTimeImmutable
    {
        return $this->statusChangedAt;
    }

    public function getStatusNextCheckAt(): ?\DateTimeImmutable
    {
        return $this->statusNextCheckAt;
    }

    public function getStatusFailures(): int
    {
        return $this->statusFailures;
    }

    public function getStatusError(): ?string
    {
        return $this->statusError;
    }

    /**
     * When the automatic ship last failed or was refused (ADR-0034); written by DoctrineAutoShipStore.
     *
     * @return \DateTimeImmutable|null the time, or null when never
     */
    public function getAutoShipAttemptedAt(): ?\DateTimeImmutable
    {
        return $this->autoShipAttemptedAt;
    }
}
