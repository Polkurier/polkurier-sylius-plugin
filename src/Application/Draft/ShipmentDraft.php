<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Carrier\PickupRules;
use Polkurier\SyliusPlugin\Domain\Carrier\ServiceOptions;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\Problem;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;
use Polkurier\SyliusPlugin\Domain\Shipment\ValidationReport;

/**
 * Shipment draft computed on the fly from a Sylius shipment (ADR-0011 D3: not persisted before P6).
 *
 * The request is always built, even when configuration is missing, so the admin sees every problem
 * at once; `report` holds both the domain validation and the draft-level problems (order and
 * shipment state, missing sender, template or service, uncertain street split). Only a draft whose
 * report is sendable may be priced or submitted.
 *
 * @internal
 */
final class ShipmentDraft
{
    /**
     * @param int              $shipmentId     Sylius shipment id the draft belongs to
     * @param ShipmentRequest  $request        request as it would be sent
     * @param ValidationReport $report         all problems, errors block, warnings inform
     * @param WeightSource     $weightSource   origin of the parcel weight; one per draft, Manual when the admin's parcel list replaces the computed parcel
     * @param bool             $streetConfident whether the recipient street split is certain (D2)
     * @param bool             $usesPoint      whether the request delivers to a recipient pickup point
     * @param string|null      $senderName     label of the sender used, null when none configured
     * @param string|null      $templateName   label of the parcel template used, null when none
     * @param string|null      $serviceName    display name of the effective service (the admin's choice, else the mapped one,
     *                                         ADR-0014 W6); the code when the chosen one is not on the active account; null when none
     * @param StoredDraft|null $stored         the admin's stored edits and their version; null when computed only (P6)
     * @param CodSource        $codSource      why the request has (or lacks) cash on delivery (P7)
     * @param string|null      $bankAccountName label of the COD payout account used, null without COD or account
     * @param InsuranceSource  $insuranceSource why the request has (or lacks) a declared value (P9)
     * @param PickupRules      $pickupRules    what the active account's carrier list says about the pickup (P10); unknown without an entry
     * @param PickupPoint|null $recipientPoint snapshot of the recipient point sent, for display (P11); null when none is sent
     * @param RecipientPointSource $recipientPointSource whether that point is the customer's or the admin's (P11)
     * @param bool             $pointService   whether the effective service delivers to a recipient pickup point (P11, W6)
     * @param CoverAddressSource $coverAddressSource whether the label address is the channel default or the admin's choice (P11a);
     *                                               set even when that template is gone (then $coverAddress is null)
     * @param string|null      $coverAddressName admin label of the label address template used, null when none is used
     * @param Party|null       $coverAddress   label address sent instead of the sender's (P11a), for display; null when none is sent
     * @param ServiceOptions   $serviceOptions additional flags and fields the active account's carrier list reports for the service (P13); unknown without an entry
     * @param AdditionalServicesSource $additionalServicesSource whether the request's services are the channel defaults or the admin's choice (P13 S2)
     * @param Party|null       $orderRecipient the recipient built from the order alone (ADR-0014 W3): the parser split of the
     *                                         order street and no recipient override. Its point id is the one of the effective
     *                                         recipient (the customer's or the admin's point, P11), because the point is not
     *                                         part of the recipient section and "Restore" keeps it; so it differs from the
     *                                         request's recipient only in the overridden address and contact fields. It is the
     *                                         value the recipient section inherits (InheritedDraftValues). PrepareShipmentDraft
     *                                         always sets it; null only in a draft built by hand
     * @param bool             $orderStreetConfident whether the parser split of the order street alone is confident
     *                                         (ADR-0014 W3-D10); unlike $streetConfident it ignores the admin's street
     *                                         override, so the form can still offer to confirm an uncertain split
     * @param CodSettlement    $inheritedCodSettlement the channel's default COD settlement term (ADR-0014 W4c): what the
     *                                         draft sends without the admin's choice; known also without cash on
     *                                         delivery, so the form prefill and the save compare with it
     * @param CodReturn        $inheritedCodReturn the channel's default COD return method (ADR-0014 W4c), likewise
     * @param string|null      $defaultServiceCode service of the shipping method mapping (ADR-0014 W6-D2), the default the
     *                                         admin's service choice overrides; null when the shipping method has no mapping.
     *                                         The effective service is the request's service code
     * @param string|null      $defaultServiceName display name stored with that mapping; null without a mapping
     * @param bool|null        $defaultPointService whether the mapping's service delivers to a recipient pickup point, i.e.
     *                                         whether the customer chose delivery to a point at checkout (W6, Q2); null
     *                                         without a mapping, when the customer's choice is unknown
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly ShipmentRequest $request,
        public readonly ValidationReport $report,
        public readonly WeightSource $weightSource,
        public readonly bool $streetConfident,
        public readonly bool $usesPoint,
        public readonly ?string $senderName,
        public readonly ?string $templateName,
        public readonly ?string $serviceName,
        public readonly ?StoredDraft $stored = null,
        public readonly CodSource $codSource = CodSource::None,
        public readonly ?string $bankAccountName = null,
        public readonly InsuranceSource $insuranceSource = InsuranceSource::None,
        public readonly PickupRules $pickupRules = new PickupRules(),
        public readonly ?PickupPoint $recipientPoint = null,
        public readonly RecipientPointSource $recipientPointSource = RecipientPointSource::None,
        public readonly bool $pointService = false,
        public readonly CoverAddressSource $coverAddressSource = CoverAddressSource::None,
        public readonly ?string $coverAddressName = null,
        public readonly ?Party $coverAddress = null,
        public readonly ServiceOptions $serviceOptions = new ServiceOptions(),
        public readonly AdditionalServicesSource $additionalServicesSource = AdditionalServicesSource::None,
        public readonly ?Party $orderRecipient = null,
        public readonly bool $orderStreetConfident = true,
        public readonly CodSettlement $inheritedCodSettlement = CodSettlement::DEFAULT,
        public readonly CodReturn $inheritedCodReturn = CodReturn::DEFAULT,
        public readonly ?string $defaultServiceCode = null,
        public readonly ?string $defaultServiceName = null,
        public readonly ?bool $defaultPointService = null,
    ) {
    }

    /**
     * True when the effective service delivers otherwise than the customer chose at checkout (ADR-0014 W6, Q2): to a
     * point while the mapping's service delivers to the door, or the other way round. False when the customer's choice
     * is unknown (no mapping).
     */
    public function deliveryModeChanged(): bool
    {
        return null !== $this->defaultPointService && $this->defaultPointService !== $this->pointService;
    }

    /**
     * Additional services the admin may choose for this draft (P13 S2): every whitelisted service the
     * carrier list does not report as unavailable (the recipient SMS services are never reported, so they
     * are offered unless the service skips them for this product, see AdditionalService::isSkippedBy()), plus the ones the request already has, so that a stored choice the service no longer
     * offers can still be seen and unticked.
     *
     * @return list<AdditionalService> in whitelist order
     */
    public function offeredServices(): array
    {
        $requested = array_flip($this->request->getAdditionalServices());
        $offered = [];
        foreach (AdditionalService::cases() as $service) {
            if (isset($requested[$service->value]) ||
                (!$service->isCatalogChecked() && !$service->isSkippedBy($this->request->getServiceCode())) ||
                ($service->isCatalogChecked() && false !== $this->serviceOptions->flagAvailable($service->value))) {
                $offered[] = $service;
            }
        }

        return $offered;
    }

    /**
     * True when the courier is ordered to collect the parcel, so pickup windows are worth asking for: the effective
     * `nocourierorder` is false. The effective value is the request's pickup, else the stored choice, else the
     * carrier list default (ADR-0011 P10).
     */
    public function ordersCourier(): bool
    {
        $noCourierOrder = true === $this->request->getPickup()?->noCourierOrder ||
            ($this->stored?->overrides->pickup?->noCourierOrder ?? $this->pickupRules->noCourierOrderDefault);

        return !$noCourierOrder;
    }

    /**
     * True when the order is not paid and the request carries no cash on delivery (ADR-0013 change 2026-11-27).
     *
     * Derived from the draft's own report (the `order.payment_state:unpaid` problem PrepareShipmentDraft adds), so the
     * draft page, the confirmation page and CreateShipment share one rule: the courier collects nothing, which is
     * right only when the admin says so explicitly on the confirmation page. Covers both an unmapped payment method
     * and COD switched off by hand.
     */
    public function isUnpaidWithoutCod(): bool
    {
        foreach ($this->report->forPath('order.payment_state') as $problem) {
            if (Problem::UNPAID === $problem->code) {
                return true;
            }
        }

        return false;
    }

    /** True when nothing blocks submitting the request. */
    public function isSendable(): bool
    {
        return $this->report->isSendable();
    }

    /**
     * True when nothing blocks pricing the request (P10): like isSendable(), except that pickup errors do
     * not block, because the admin fetches the pickup windows only once the rest of the draft is right, and
     * neither does the unverified additional data of a carrier list stored before P13 (D6), which only
     * blocks the future shipment creation.
     */
    public function isQuotable(): bool
    {
        foreach ($this->report->getErrors() as $problem) {
            $unverifiedOptions = 'additional_fields' === $problem->path && Problem::UNVERIFIED === $problem->code;
            if ('pickup' !== $problem->path && !str_starts_with($problem->path, 'pickup.') && !$unverifiedOptions) {
                return false;
            }
        }

        return true;
    }

    /**
     * True when the draft may be priced against other services (ADR-0014 W6-D10): every error is one a different
     * service may not have. The comparison exists to pick another service, so problems of the current service
     * (carrier fields, pickup, point, cash on delivery, insurance, shipment type, label address, foreign delivery) must not
     * block it; the rest (sender, recipient address, parcels, order and shipment state, description, unconfigured
     * COD account) holds for every service and does. Warnings never block.
     */
    public function isComparable(): bool
    {
        foreach ($this->report->getErrors() as $problem) {
            if (!self::dependsOnService($problem)) {
                return false;
            }
        }

        return true;
    }

    private static function dependsOnService(Problem $problem): bool
    {
        $path = $problem->path;
        $code = $problem->code;

        return match (true) {
            'courier' === $path,
            str_starts_with($path, 'courierservice'),
            str_starts_with($path, 'pickup'),
            str_starts_with($path, 'additional_fields'),
            'recipient.point_id' === $path,
            'sender.point_id' === $path => true,
            'COD' === $path => Problem::NOT_AVAILABLE === $code,
            'insurance' === $path => Problem::NOT_AVAILABLE === $code || Problem::REQUIRED === $code,
            'shipmenttype' === $path => Problem::NOT_AVAILABLE === $code,
            'cover_address' === $path => Problem::NOT_AVAILABLE === $code || Problem::UNREPORTED === $code,
            'recipient.country' === $path => Problem::FOREIGN_NOT_SUPPORTED === $code,
            default => false,
        };
    }
}
