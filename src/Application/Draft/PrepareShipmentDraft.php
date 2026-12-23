<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Pickup\PickupFingerprint;
use Polkurier\SyliusPlugin\Application\Port\ActiveServiceCatalog;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Application\Port\Result\CatalogService;
use Polkurier\SyliusPlugin\Application\Port\Result\CatalogServiceState;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredBankAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredCoverAddress;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredParcelTemplate;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredSender;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredService;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupDay;
use Polkurier\SyliusPlugin\Application\Port\Result\RecipientPoint;
use Polkurier\SyliusPlugin\Application\Port\Result\ShippingDefaults;
use Polkurier\SyliusPlugin\Application\Port\ShipmentRecipientPoints;
use Polkurier\SyliusPlugin\Application\Port\ShipmentWeights;
use Polkurier\SyliusPlugin\Application\Port\ShippingConfiguration;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Carrier\PickupRules;
use Polkurier\SyliusPlugin\Domain\Carrier\PointRequirement;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\Carrier\ServiceOptions;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\CashOnDelivery;
use Polkurier\SyliusPlugin\Domain\Shipment\DescriptionTemplate;
use Polkurier\SyliusPlugin\Domain\Shipment\InsuranceDefaultMode;
use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\Parcel;
use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\Pickup;
use Polkurier\SyliusPlugin\Domain\Shipment\Problem;
use Polkurier\SyliusPlugin\Domain\Shipment\Severity;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequestValidator;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddressSplitter;
use Polkurier\SyliusPlugin\Domain\Shipment\ValidationReport;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * Builds the editable shipment draft of a Sylius shipment (ADR-0011).
 *
 * Application layer use case: turns the order data read by the Sylius adapter (DraftSource) and the
 * channel configuration into a ShipmentRequest plus a ValidationReport, without ever sending
 * anything. Missing configuration is reported as a problem, never thrown, so the admin screen can
 * always render the draft and show what to fix.
 *
 * Also decides cash on delivery (D6, D11, P7): the payment method mapping or the admin's override
 * switches it on, the amount is the order total and the payout account the channel default, and an
 * unpaid order only warns when it is not cash on delivery.
 *
 * Uses the admin's service choice instead of the shipping method mapping's when one is stored (ADR-0014 W6); every rule
 * below then applies to that effective service.
 *
 * Checks the mapped service against the active account's carrier list entry (P8): the domain rules of
 * ShipmentRequestValidator::validateForService(), plus warnings when the entry is missing, has no
 * reported capabilities or contradicts the mapping's pickup point setting.
 *
 * Applies the channel shipping defaults (P9): the unit of the variant weights, the description
 * template and the default insurance, each only where the admin did not override the value.
 *
 * Decides the sender drop-off point and the courier pickup (P10): the sender's point is sent only to a
 * service that takes a point of that provider, and the pickup follows the admin's stored choice or the
 * carrier list's `nocourierorder` default. The clock decides whether a stored pickup day has passed.
 *
 * Decides the recipient pickup point (P11): the admin's point first, then the customer's, each only when
 * RecipientPointRule says it still fits the shipment.
 *
 * Decides the label address (P11a): the admin's choice (a template or explicitly none), else the channel's
 * default template; a template that is gone blocks the draft, and so does a service that reports no label
 * address service.
 *
 * Collaborates with the ports ShippingConfiguration, ShipmentWeights, ShipmentRecipientPoints and
 * ActiveServiceCatalog (the only sources of data), with the domain StreetAddressSplitter,
 * ShipmentRequestValidator and PointServiceRegistry, and with RecipientPointRule. The default rule
 * assumes the `http` transport, so a simulated point is never sent unless the mock transport is wired.
 *
 * @internal
 */
final class PrepareShipmentDraft
{
    public function __construct(
        private readonly ShippingConfiguration $configuration,
        private readonly ShipmentWeights $weights,
        private readonly ShipmentRecipientPoints $points,
        private readonly StreetAddressSplitter $splitter,
        private readonly ShipmentRequestValidator $validator,
        private readonly PointServiceRegistry $pointServices,
        private readonly ActiveServiceCatalog $catalog,
        private readonly ClockInterface $clock = new NativeClock(),
        private readonly RecipientPointRule $pointRule = new RecipientPointRule(ApiTransport::Http->value),
    ) {
    }

    /**
     * Prepares the draft shown before the admin creates a Zlecenie.
     *
     * Unconfigured parts (service, sender, parcel template) become a single NOT_CONFIGURED problem
     * each instead of a list of per-field "required" errors, so the admin sees the real cause (D2,
     * D5, D11). The order and shipment state checks live here, not in the domain validator, because
     * they depend on Sylius state rather than on the request.
     *
     * The admin's stored overrides (P6, D3) are applied on top of the computed values. Overrides
     * that replace a lookup also skip its query: a resolved sender skips the default sender, an
     * overridden parcel list with an overridden type skips the weights and the template. The list replaces the one computed parcel as a whole, row by row in the order entered, with one WeightSource (Manual) for the draft (ADR-0014 W5-D2, W5-D7); the "not configured" template replacements apply to the computed parcel only, never to an override list. A stored sender
     * that vanished falls back to the channel default with a warning, and a recipient override whose
     * RecipientFingerprint no longer matches the order recipient data is ignored as a whole with
     * `recipient: stale_override` (a warning), so stale edits are never silently sent (ADR-0014 W3-D1;
     * a legacy street correction still matches by its address fingerprint, W3-D2). A matching override
     * replaces each field it carries; a PL postcode is normalized like the order's, and an overridden
     * street counts as a certain split. The draft's order recipient never carries the override.
     *
     * Cash on delivery follows D6: effective COD comes from the override, else from the payment method
     * mapping (queried only when the order has a payment method). The amount is the order total, or
     * the typed amount which is always PLN; a non-PLN order without a typed amount is left to the
     * validator (`unsupported_currency`, an error). A stored bank account that vanished falls back to
     * the channel default with a warning; no account at all is left to the validator (`required`). The
     * account is looked up only when COD is on. An order total shared by several shipments warns,
     * because each shipment would collect it.
     *
     * The effective service is the admin's choice, else the mapping's (ADR-0014 W6-D2); see effectiveService(). A choice
     * resolves a missing mapping (no `courier: not_configured`). Every service rule below keys off the effective service:
     * a point it does not take is not sent, a point of another network warns `recipient.point_id: point_mismatch`, a point
     * service without a fitting point reports `recipient.point_id: required`, and a pickup day, carrier fields, cash on
     * delivery or insurance it does not fit are reported as for a mapped service; nothing stored is cleared (W6-D4).
     *
     * Service rules (P8) use the channel's active account entry, looked up once and only when a
     * service is mapped or chosen. A pickup point is needed when the registry or the mapping says so, or when
     * the offered entry requires a recipient point; the point id is read only then. Without a
     * snapshot, or with an entry that reports no capabilities, the capability rules are skipped and
     * the draft warns `courier: unverified`; a service missing from the list warns
     * `courier: service_unavailable`. A stale snapshot is used as is.
     *
     * Channel shipping defaults (P9) are read at most once, and only when a value is not overridden:
     * the weight unit for a complete variant weight of a computed parcel, the description template
     * (a cut description warns `description: too_long`) and the default insurance. An insurance
     * override wins, 0 meaning explicitly none. The order total default needs a PLN order (else it is
     * skipped with `insurance: unsupported_currency`) and warns `insurance: multiple_shipments` when
     * the order has several shipments; a default on a service that reports no insurance is skipped with
     * `insurance: not_available` (a warning), while a manual amount there stays the validator's error.
     * The insurance is decided before the service rules, so a default satisfies "COD requires insurance".
     * Cash on delivery on an order with several shipments and no typed amount reports the blocking error
     * `COD.codamount: multiple_shipments` (the fallback would collect the full order total on every parcel),
     * so the order is not sent until the admin types the amount of this shipment.
     *
     * Additional order (ADR-0024 H6, H7): when the shipment has other live Polkurier orders (DraftSource::$otherLiveOrders),
     * the payment method no longer switches cash on delivery on, cash on delivery switched on by hand without a typed
     * amount reports the blocking error `COD.codamount: additional_order` (instead of `multiple_shipments`), and the
     * channel's order-total insurance is skipped with the warning `insurance: additional_order`. A manual or fixed
     * insurance is unchanged. The rule reads the count, not the stored columns, so it also holds after "reset".
     *
     * Sender point and pickup (P10) need no query of their own. The sender's drop-off point is kept only
     * when the registry maps the service to the sender's point provider and the offered entry does not
     * say the service takes no sender point; otherwise it is stripped from the request. A kept point the
     * admin has not confirmed warns `sender.point_id: unverified`. The pickup rules come from the offered
     * entry (unknown without one). Effective `nocourierorder` is the stored choice, else the entry's
     * default, which is "no courier" for the services of PointServiceRegistry::skipsCourierByDefault(); when true the
     * request skips the courier order. Otherwise a stored day is used only when
     * it was chosen for the current query (PickupFingerprint; else `pickup: stale`, a warning) and is not
     * before today in Europe/Warsaw (else `pickup.pickupdate: expired`, an error). The pickup is set
     * before validation, so the validator's pickup rules see it.
     *
     * Recipient point (P11): only for a point service. The admin's stored point is used when it fits
     * (RecipientPointRule), else it is skipped with `recipient.point_id: point_mismatch` (a warning) and
     * the customer's point is read; that one is skipped the same way. Without a fitting point the draft
     * reports `recipient.point_id: required`. A used point confirmed in another environment than the
     * channel's active one warns `recipient.point_id: other_environment`. The customer's point is not read
     * when the admin's point is used.
     *
     * Label address (P11a): a stored choice wins (explicitly none, or a template of the order's channel),
     * else the channel default pointer (read with the memoized channel defaults). The template is read
     * only when one is to be used, so inheriting without a default or choosing none costs no query. A
     * template that is gone (deleted, of another channel, or a stored choice without id) reports
     * `cover_address: not_configured`, an error, and the request carries no label address. A service whose
     * offered entry reports capabilities with the label address unavailable reports
     * `cover_address: not_available` (an error); reported capabilities without the flag (a list stored
     * before P11a) warn `cover_address: unreported`. Without a snapshot or capabilities `courier: unverified`
     * already warns, so nothing is added.
     *
     * Additional options (P13): the offered entry's ServiceOptions go to the draft for display. The request's
     * additional services (S2) are the admin's choice, else the channel defaults minus the ones the carrier
     * list reports unavailable and minus a default recipient SMS without a Polish mobile number (warning;
     * the effective recipient phone counts, i.e. after the admin's override, W3-D7);
     * the request's carrier fields (S3) are the stored ones the service still defines; with the options reported a
     * stored field the service no longer defines is dropped with a `stale` warning (never its value), with the options
     * unreported nothing is sent and the stored values stay as they are. A required field of the service is reported by the validator
     * (`additional_fields.<name>: required`, blocks the quote); a carrier list without options while it reports
     * capabilities gives `additional_fields: unverified`, which blocks the creation only.
     *
     * @param DraftSource      $source order, shipment and recipient data read from Sylius
     * @param StoredDraft|null $stored the admin's saved edits; null computes the draft from the order only
     *
     * @return ShipmentDraft the request to edit and send, with problems of the request and of the draft
     */
    public function prepare(DraftSource $source, ?StoredDraft $stored = null): ShipmentDraft
    {
        $overrides = $stored?->overrides;
        $defaults = null;
        $channelDefaults = function () use ($source, &$defaults): ShippingDefaults {
            return $defaults ??= $this->configuration->shippingDefaults($source->channelCode);
        };

        $mappedService = null !== $source->shippingMethodCode
            ? $this->configuration->serviceFor($source->channelCode, $source->shippingMethodCode)
            : null;
        [$service, $catalogEntry] = $this->effectiveService($source->channelCode, $mappedService, $overrides?->serviceCode);
        $serviceCode = $service?->code ?? '';
        $offeredCarrier = $catalogEntry?->carrier;

        $isPointService = null !== $service && (
            $this->pointServices->requiresPoint($service->code, $service->requiresPoint) ||
            PointRequirement::Required === $offeredCarrier?->getRecipientPoint()
        );
        $staleProblems = [];
        [$recipientPoint, $pointSource] = null !== $service && $isPointService
            ? $this->recipientPoint($source, $service->code, $overrides?->recipientPoint, $catalogEntry?->environment, $staleProblems)
            : [null, RecipientPointSource::None];
        $pointId = $recipientPoint?->point->getId();
        $usesPoint = null !== $pointId;

        $split = $this->splitter->split($source->street);

        $sender = null;
        if (null !== $overrides?->senderId) {
            $sender = $this->configuration->senderOf($source->channelCode, $overrides->senderId);
        }
        if (null === $sender) {
            $sender = $this->configuration->defaultSender($source->channelCode);
            if (null !== $overrides?->senderId && null !== $sender) {
                $staleProblems[] = new Problem('sender', Problem::NOT_CONFIGURED, Severity::Warning);
            }
        }

        $parcelOverrides = $overrides?->parcels;
        $typeOverride = $overrides?->shipmentType;
        $template = null !== $parcelOverrides && null !== $typeOverride
            ? null
            : $this->configuration->defaultParcelTemplate($source->channelCode);
        if (null !== $parcelOverrides) {
            $parcels = array_map(static fn (ParcelOverride $parcel): Parcel => new Parcel(
                $parcel->lengthCm,
                $parcel->widthCm,
                $parcel->heightCm,
                $parcel->weightGrams,
                $parcel->amount,
                $parcel->packType,
            ), $parcelOverrides);
            $weightSource = WeightSource::Manual;
        } else {
            [$parcel, $weightSource] = $this->parcel($source->shipmentId, $template, $channelDefaults);
            $parcels = [$parcel];
        }

        $streetConfident = $split->confident;
        $orderRecipient = $this->recipient($source, $split->address, $pointId);
        $recipient = $orderRecipient;
        $recipientOverride = $overrides?->recipient;
        if (null !== $recipientOverride && !$recipientOverride->isEmpty()) {
            if (RecipientFingerprint::matches($recipientOverride->sourceFingerprint, $source, $recipientOverride)) {
                $recipient = $recipientOverride->fields()->applyTo($orderRecipient);
                $streetConfident = $streetConfident || null !== $recipientOverride->street;
            } else {
                $staleProblems[] = new Problem('recipient', Problem::STALE_OVERRIDE, Severity::Warning);
            }
        }

        [$cod, $codSource, $bankAccount] = $this->cashOnDelivery($source, $overrides, $channelDefaults, $staleProblems);
        [$insurance, $insuranceSource] = $this->insurance($source, $overrides, $catalogEntry, $channelDefaults, $staleProblems);
        [$coverAddress, $coverAddressSource] = $this->coverAddress($source, $overrides?->coverAddress, $catalogEntry, $channelDefaults, $staleProblems);

        [$services, $servicesSource] = $this->additionalServices($serviceCode, $recipient, $overrides?->additionalServices, $offeredCarrier?->getOptions(), $channelDefaults, $staleProblems);

        $additionalFields = $this->additionalFields($overrides?->additionalFields ?? [], $offeredCarrier?->getOptions(), $staleProblems);

        $request = new ShipmentRequest(
            $serviceCode,
            $typeOverride ?? $template?->shipmentType ?? ShipmentType::Box,
            $this->description($source->orderNumber, $overrides?->description, $channelDefaults, $staleProblems),
            $this->senderParty($sender, $serviceCode, $offeredCarrier, $staleProblems),
            $recipient,
            $parcels,
            $cod,
            $insurance,
            additionalServices: array_map(static fn (AdditionalService $service): string => $service->value, $services),
            additionalFields: $additionalFields,
            coverAddress: $coverAddress?->party,
        );
        $pickupRules = $offeredCarrier?->getPickupRules() ?? PickupRules::unknown();
        if ($this->pointServices->skipsCourierByDefault($serviceCode)) {
            $pickupRules = $pickupRules->withNoCourierOrderDefault();
        }
        $request = $request->withPickup($this->pickup($request, $overrides?->pickup, $pickupRules, $staleProblems));

        $problems = $this->validatorProblems($request, $service, $sender, $template, null !== $parcelOverrides);
        if (null !== $catalogEntry) {
            array_push($problems, ...$this->serviceProblems($request, $catalogEntry, $isPointService));
        }
        array_push($problems, ...$staleProblems);

        if ($isPointService && !$usesPoint) {
            $problems[] = new Problem('recipient.point_id', Problem::REQUIRED);
        }
        if (!$streetConfident) {
            $problems[] = new Problem('recipient.street', Problem::UNCERTAIN_SPLIT, $usesPoint ? Severity::Warning : Severity::Error);
        }
        $eligibility = DraftEligibility::of($source->orderState, $source->shipmentState);
        if (DraftEligibility::Closed === $eligibility) {
            if (DraftEligibility::Closed === DraftEligibility::of($source->orderState, 'ready')) {
                $problems[] = new Problem('order.state', Problem::ORDER_NOT_NEW);
            }
            if (DraftEligibility::Closed === DraftEligibility::of('new', $source->shipmentState)) {
                $problems[] = new Problem('shipment.state', Problem::SHIPMENT_NOT_READY);
            }
        } else {
            if ($eligibility->isWarned()) {
                $problems[] = new Problem('shipment.state', Problem::ALREADY_SHIPPED, Severity::Warning);
            }
            if ($source->hasTracking) {
                $problems[] = new Problem('shipment.tracking', Problem::TRACKING_PRESENT, Severity::Warning);
            }
        }
        if (null === $cod && 'paid' !== $source->paymentState) {
            $problems[] = new Problem('order.payment_state', Problem::UNPAID, Severity::Warning);
        }

        return new ShipmentDraft(
            shipmentId: $source->shipmentId,
            request: $request,
            report: new ValidationReport($problems),
            weightSource: $weightSource,
            streetConfident: $streetConfident,
            usesPoint: $usesPoint,
            senderName: $sender?->name,
            templateName: $template?->name,
            serviceName: $service?->name,
            stored: $stored,
            codSource: $codSource,
            bankAccountName: $bankAccount?->name,
            insuranceSource: $insuranceSource,
            pickupRules: $pickupRules,
            recipientPoint: $recipientPoint?->point,
            recipientPointSource: $pointSource,
            pointService: $isPointService,
            coverAddressSource: $coverAddressSource,
            coverAddressName: $coverAddress?->name,
            coverAddress: $coverAddress?->party,
            serviceOptions: $offeredCarrier?->getOptions() ?? ServiceOptions::unknown(),
            additionalServicesSource: $servicesSource,
            orderRecipient: $orderRecipient,
            orderStreetConfident: $split->confident,
            inheritedCodSettlement: $channelDefaults()->codSettlement,
            inheritedCodReturn: $channelDefaults()->codReturn,
            defaultServiceCode: $mappedService?->code,
            defaultServiceName: $mappedService?->name,
            defaultPointService: null === $mappedService ? null : $this->isMappedPointService($source->channelCode, $mappedService, $service, $isPointService),
        );
    }

    /**
     * The service the draft sends (ADR-0014 W6-D1, W6-D2) and its entry on the channel's active account, looked up once.
     *
     * The admin's choice wins over the mapping. Only its code is stored, so it is rebuilt from the active account's carrier
     * list (name) and PointServiceRegistry (whether it takes a point); a code the list does not offer (another environment,
     * refreshed list) is kept with the code as its name and gets the same problems as a mapped service missing from the
     * list (W6-D3), never the mapping instead. A choice equal to the mapping's code is the mapping.
     *
     * @return array{0: ConfiguredService|null, 1: CatalogService|null} null service without a mapping or a choice
     */
    private function effectiveService(string $channelCode, ?ConfiguredService $mapped, ?string $chosenCode): array
    {
        if (null === $chosenCode || $chosenCode === $mapped?->code) {
            return [$mapped, null !== $mapped ? $this->catalog->find($channelCode, $mapped->code) : null];
        }

        $entry = $this->catalog->find($channelCode, $chosenCode);
        $carrier = $entry->carrier;

        return [
            new ConfiguredService(
                $chosenCode,
                $carrier?->getName() ?? $chosenCode,
                null !== $this->pointServices->providerFor($chosenCode) || PointRequirement::Required === $carrier?->getRecipientPoint(),
            ),
            $entry,
        ];
    }

    /**
     * Whether the mapping's service delivers to a recipient point, i.e. what the customer chose at checkout (W6, Q2). Reuses
     * the effective service's answer when the mapping is in effect; otherwise reads the mapping's entry from the same
     * memoized snapshot (no query, no API call).
     */
    private function isMappedPointService(string $channelCode, ConfiguredService $mapped, ?ConfiguredService $effective, bool $effectiveIsPoint): bool
    {
        if ($effective?->code === $mapped->code) {
            return $effectiveIsPoint;
        }

        return $this->pointServices->requiresPoint($mapped->code, $mapped->requiresPoint) ||
            PointRequirement::Required === $this->catalog->find($channelCode, $mapped->code)->carrier?->getRecipientPoint();
    }

    /**
     * Effective additional services of the draft (P13 S2); see prepare().
     *
     * @param string                       $serviceCode     the effective service: a default it skips is dropped
     * @param Party                        $recipient       the effective recipient: its phone decides the default SMS (W3-D7)
     * @param list<AdditionalService>|null $override        the admin's choice; null inherits the channel defaults
     * @param ServiceOptions|null          $options         the offered entry's options, null without a carrier list entry
     * @param \Closure(): ShippingDefaults $channelDefaults lazy, memoized channel defaults
     * @param list<Problem>                $problems        collects the warning of a dropped default
     *
     * @return array{0: list<AdditionalService>, 1: AdditionalServicesSource} whitelist order, no duplicates
     */
    private function additionalServices(
        string $serviceCode,
        Party $recipient,
        ?array $override,
        ?ServiceOptions $options,
        \Closure $channelDefaults,
        array &$problems,
    ): array {
        if (null !== $override) {
            return [] === $override
                ? [[], AdditionalServicesSource::None]
                : [self::inWhitelistOrder($override), AdditionalServicesSource::Admin];
        }

        $defaults = $channelDefaults()->defaultServices;
        if ([] === $defaults) {
            return [[], AdditionalServicesSource::None];
        }

        $kept = [];
        foreach (self::inWhitelistOrder($defaults) as $service) {
            if (($service->isCatalogChecked() && false === $options?->flagAvailable($service->value)) || $service->isSkippedBy($serviceCode)) {
                continue;
            }
            if ($service->requiresRecipientMobile() && !WireFormat::isPolishMobile($recipient->getPhone(), $recipient->getCountryCode())) {
                $problems[] = new Problem('courierservice.' . $service->value, Problem::RECIPIENT_NOT_MOBILE, Severity::Warning);

                continue;
            }
            $kept[] = $service;
        }

        return [$kept, AdditionalServicesSource::Channel];
    }

    /**
     * Carrier fields of the request (P13 S3); see prepare().
     *
     * @param array<string, string> $stored  the admin's values, field name => value
     * @param ServiceOptions|null   $options the offered entry's options, null without a carrier list entry
     * @param list<Problem>         $problems collects the warning of a dropped field
     *
     * @return array<string, string> the values to send
     */
    private function additionalFields(array $stored, ?ServiceOptions $options, array &$problems): array
    {
        if ([] === $stored || true !== $options?->reported) {
            return [];
        }

        $sent = [];
        foreach ($stored as $name => $value) {
            if (null === $options->field($name)) {
                $problems[] = new Problem('additional_fields.' . $name, Problem::STALE, Severity::Warning);

                continue;
            }
            $sent[$name] = $value;
        }

        return $sent;
    }

    /**
     * @param list<AdditionalService> $services
     *
     * @return list<AdditionalService> without duplicates, in whitelist order
     */
    private static function inWhitelistOrder(array $services): array
    {
        return array_values(array_filter(
            AdditionalService::cases(),
            static fn (AdditionalService $case): bool => in_array($case, $services, true),
        ));
    }

    /**
     * Effective label address of the draft (P11a); see prepare().
     *
     * @param \Closure(): ShippingDefaults $channelDefaults lazy, memoized channel defaults
     * @param list<Problem>                $problems        collects the missing template and capability problems
     *
     * @return array{0: ConfiguredCoverAddress|null, 1: CoverAddressSource}
     */
    private function coverAddress(
        DraftSource $source,
        ?CoverAddressOverride $override,
        ?CatalogService $catalogEntry,
        \Closure $channelDefaults,
        array &$problems,
    ): array {
        if (null === $override) {
            $addressId = $channelDefaults()->defaultCoverAddressId;
            if (null === $addressId) {
                return [null, CoverAddressSource::None];
            }
            $origin = CoverAddressSource::Channel;
        } elseif (!$override->enabled) {
            return [null, CoverAddressSource::None];
        } else {
            $addressId = $override->addressId;
            $origin = CoverAddressSource::Admin;
        }

        $address = null !== $addressId ? $this->configuration->coverAddressOf($source->channelCode, $addressId) : null;
        if (null === $address) {
            $problems[] = new Problem('cover_address', Problem::NOT_CONFIGURED);

            return [null, $origin];
        }

        $capabilities = $catalogEntry?->carrier?->getCapabilities();
        if (null !== $capabilities && $capabilities->reported) {
            if (false === $capabilities->coverAddress) {
                $problems[] = new Problem('cover_address', Problem::NOT_AVAILABLE);
            } elseif (null === $capabilities->coverAddress) {
                $problems[] = new Problem('cover_address', Problem::UNREPORTED, Severity::Warning);
            }
        }

        return [$address, $origin];
    }

    /**
     * Effective recipient point of a point service (P11); see prepare().
     *
     * @param list<Problem> $problems collects the stale and unverified point warnings
     *
     * @return array{0: RecipientPoint|null, 1: RecipientPointSource}
     */
    private function recipientPoint(
        DraftSource $source,
        string $serviceCode,
        ?RecipientPoint $adminPoint,
        ?ApiEnvironment $activeEnvironment,
        array &$problems,
    ): array {
        $provider = $this->pointServices->providerFor($serviceCode);
        $chosen = null;
        $origin = RecipientPointSource::None;
        $stale = false;

        if (null !== $adminPoint) {
            if ($this->pointRule->fits($adminPoint, $provider, $source->countryCode)) {
                [$chosen, $origin] = [$adminPoint, RecipientPointSource::Admin];
            } else {
                $stale = true;
            }
        }
        if (null === $chosen) {
            $customerPoint = $this->points->pointFor($source->shipmentId);
            if (null !== $customerPoint && $this->pointRule->fits($customerPoint, $provider, $source->countryCode)) {
                [$chosen, $origin] = [$customerPoint, RecipientPointSource::Customer];
            } elseif (null !== $customerPoint) {
                $stale = true;
            }
        }

        if ($stale) {
            $problems[] = new Problem('recipient.point_id', Problem::POINT_MISMATCH, Severity::Warning);
        }
        if (null !== $chosen && $this->pointRule->environmentDiffers($chosen, $activeEnvironment)) {
            $problems[] = new Problem('recipient.point_id', Problem::OTHER_ENVIRONMENT, Severity::Warning);
        }

        return [$chosen, $origin];
    }

    /**
     * The sender as sent (P10): its drop-off point only when the service takes a point of its provider.
     *
     * @param list<Problem> $problems collects the warning of a kept but unconfirmed point
     */
    private function senderParty(?ConfiguredSender $sender, string $serviceCode, ?Carrier $offeredCarrier, array &$problems): Party
    {
        if (null === $sender) {
            return new Party('', new StreetAddress(''), '', '', 'PL', '', '');
        }
        if (!$sender->party->usesPoint()) {
            return $sender->party;
        }

        $provider = $this->pointServices->senderProviderFor($serviceCode);
        $keep = null !== $provider &&
            $provider === $sender->pointProvider &&
            PointRequirement::None !== $offeredCarrier?->getSenderPoint();
        if (!$keep) {
            return $sender->party->withPointId(null);
        }
        if (!$sender->pointConfirmed) {
            $problems[] = new Problem('sender.point_id', Problem::UNVERIFIED, Severity::Warning);
        }

        return $sender->party;
    }

    /**
     * Effective courier pickup of the request (P10); see prepare().
     *
     * @param list<Problem> $problems collects the stale and expired choice problems
     */
    private function pickup(ShipmentRequest $request, ?PickupOverride $override, PickupRules $rules, array &$problems): ?Pickup
    {
        if ($override?->noCourierOrder ?? $rules->noCourierOrderDefault) {
            return Pickup::withoutCourier();
        }
        if (null === $override?->date) {
            return null;
        }
        if ($override->fingerprint !== PickupFingerprint::of(PickupWindowQuery::fromRequest($request))) {
            $problems[] = new Problem('pickup', Problem::STALE, Severity::Warning);

            return null;
        }
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d');
        if (1 === preg_match(PickupDay::DATE_PATTERN, $override->date) && $override->date < $today) {
            $problems[] = new Problem('pickup.pickupdate', Problem::EXPIRED);

            return null;
        }

        return new Pickup($override->date, $override->timeFrom, $override->timeTo);
    }

    /**
     * Effective cash on delivery of the draft (D6): override first, then the payment method mapping. A settlement
     * term or return method the override leaves open is the channel default (ADR-0014 W4c), not the built-in constant.
     *
     * @param \Closure(): ShippingDefaults $channelDefaults lazy, memoized channel defaults
     * @param list<Problem> $problems collects the draft-level warnings (stale bank account, several shipments)
     *
     * @return array{0: CashOnDelivery|null, 1: CodSource, 2: ConfiguredBankAccount|null}
     */
    private function cashOnDelivery(DraftSource $source, ?DraftOverrides $overrides, \Closure $channelDefaults, array &$problems): array
    {
        $override = $overrides?->cod;
        if (null !== $override) {
            $enabled = $override->enabled;
            $codSource = CodSource::Manual;
        } elseif ($source->otherLiveOrders > 0) {
            // ADR-0024 H6: the payment method's cash on delivery was taken by the shipment's first order.
            $enabled = false;
            $codSource = CodSource::None;
        } else {
            $enabled = null !== $source->paymentMethodCode &&
                $this->configuration->isCashOnDelivery($source->channelCode, $source->paymentMethodCode);
            $codSource = $enabled ? CodSource::PaymentMethod : CodSource::None;
        }
        if (!$enabled) {
            return [null, $codSource, null];
        }

        $typedAmount = $override?->amountMinor;
        $defaults = $channelDefaults();
        $settlement = $override?->settlement ?? $defaults->codSettlement;
        $return = $override?->return ?? $defaults->codReturn;
        // A return method that needs no bank account neither stores nor resolves one (ADR-0014 W4-D5): no channel
        // default lookup and no "account not configured" warning.
        $account = null;
        if ($return->requiresBankAccount()) {
            if (null !== $override?->bankAccountId) {
                $account = $this->configuration->bankAccountOf($source->channelCode, $override->bankAccountId);
            }
            if (null === $account) {
                $account = $this->configuration->defaultBankAccount($source->channelCode);
                if (null !== $override?->bankAccountId && null !== $account) {
                    $problems[] = new Problem('COD.codbankaccount', Problem::NOT_CONFIGURED, Severity::Warning);
                }
            }
        }
        // Several shipments without a typed amount would each collect the full order total: a blocking error (SEC-6),
        // cleared only by an explicit amount for this shipment.
        // Beside other live orders of this shipment the full total would be collected twice as well (ADR-0024 H6).
        if (null === $typedAmount && $source->otherLiveOrders > 0) {
            $problems[] = new Problem('COD.codamount', Problem::ADDITIONAL_ORDER, Severity::Error);
        } elseif (null === $typedAmount && $source->shipmentCount > 1) {
            $problems[] = new Problem('COD.codamount', Problem::MULTIPLE_SHIPMENTS, Severity::Error);
        }

        return [
            new CashOnDelivery(
                $typedAmount ?? $source->orderTotalMinor,
                null !== $typedAmount ? 'PLN' : $source->currencyCode,
                $settlement,
                $return,
                $account?->number,
            ),
            $codSource,
            $account,
        ];
    }

    /**
     * Effective declared value of the draft (P9): the admin's override first, then the channel default.
     *
     * @param \Closure(): ShippingDefaults $channelDefaults lazy, memoized channel defaults
     * @param list<Problem>                $problems        collects the warnings of a skipped or shared default
     *
     * @return array{0: int|null, 1: InsuranceSource}
     */
    private function insurance(
        DraftSource $source,
        ?DraftOverrides $overrides,
        ?CatalogService $catalogEntry,
        \Closure $channelDefaults,
        array &$problems,
    ): array {
        $override = $overrides?->insuranceMinor;
        if (null !== $override) {
            return [$override > 0 ? $override : null, InsuranceSource::Manual];
        }

        $defaults = $channelDefaults();
        // ADR-0024 H7: the order's value was declared with the shipment's first order; a fixed amount still applies.
        if (InsuranceDefaultMode::OrderTotal === $defaults->insuranceMode && $source->otherLiveOrders > 0) {
            $problems[] = new Problem('insurance', Problem::ADDITIONAL_ORDER, Severity::Warning);

            return [null, InsuranceSource::None];
        }
        $pln = 'PLN' === $source->currencyCode;
        if (InsuranceDefaultMode::OrderTotal === $defaults->insuranceMode && !$pln) {
            $problems[] = new Problem('insurance', Problem::UNSUPPORTED_CURRENCY, Severity::Warning);
        }
        [$amount, $insuranceSource] = match ($defaults->insuranceMode) {
            InsuranceDefaultMode::None => [null, InsuranceSource::None],
            InsuranceDefaultMode::OrderTotal => $pln ? [$source->orderTotalMinor, InsuranceSource::ChannelOrderTotal] : [null, InsuranceSource::None],
            InsuranceDefaultMode::Fixed => [$defaults->insuranceAmountMinor, InsuranceSource::ChannelFixed],
        };
        if (null === $amount || $amount <= 0) {
            return [null, InsuranceSource::None];
        }

        $capabilities = $catalogEntry?->carrier?->getCapabilities();
        if (null !== $capabilities && $capabilities->reported && false === $capabilities->insurance) {
            $problems[] = new Problem('insurance', Problem::NOT_AVAILABLE, Severity::Warning);

            return [null, InsuranceSource::None];
        }
        if (InsuranceSource::ChannelOrderTotal === $insuranceSource && $source->shipmentCount > 1) {
            $problems[] = new Problem('insurance', Problem::MULTIPLE_SHIPMENTS, Severity::Warning);
        }

        return [$amount, $insuranceSource];
    }

    /**
     * Problems of the mapped service on the active account (P8); see prepare().
     *
     * @return list<Problem>
     */
    private function serviceProblems(ShipmentRequest $request, CatalogService $entry, bool $isPointService): array
    {
        $carrier = $entry->carrier;
        if (CatalogServiceState::NotOffered === $entry->state) {
            return [new Problem('courier', Problem::SERVICE_UNAVAILABLE, Severity::Warning)];
        }
        if (null === $carrier) {
            return [new Problem('courier', Problem::UNVERIFIED, Severity::Warning)];
        }

        $problems = $this->validator->validateForService($request, $carrier)->getProblems();
        $capabilities = $carrier->getCapabilities();
        $insurance = $request->getInsuranceMinor();
        // Unverified also when the account reported capabilities but not the one this draft relies on.
        if (!$capabilities->reported ||
            (null !== $request->getCashOnDelivery() && null === $capabilities->cashOnDelivery) ||
            (null !== $insurance && $insurance > 0 && null === $capabilities->insurance)
        ) {
            $problems[] = new Problem('courier', Problem::UNVERIFIED, Severity::Warning);
        }
        if ($isPointService && PointRequirement::None === $carrier->getRecipientPoint()) {
            $problems[] = new Problem('recipient.point_id', Problem::NOT_AVAILABLE, Severity::Warning);
        }

        return $problems;
    }

    /**
     * Validator output with the "not configured" replacements: one cause, one problem.
     *
     * @return list<Problem>
     */
    private function validatorProblems(
        ShipmentRequest $request,
        ?ConfiguredService $service,
        ?ConfiguredSender $sender,
        ?ConfiguredParcelTemplate $template,
        bool $parcelOverridden,
    ): array {
        $problems = [];
        foreach ($this->validator->validate($request)->getProblems() as $problem) {
            if (null === $service && 'courier' === $problem->path) {
                continue;
            }
            if (null === $sender && str_starts_with($problem->path, 'sender.')) {
                continue;
            }
            if (null === $template && !$parcelOverridden && in_array($problem->path, ['packs[0].length', 'packs[0].width', 'packs[0].height'], true)) {
                continue;
            }
            $problems[] = $problem;
        }

        if (null === $service) {
            $problems[] = new Problem('courier', Problem::NOT_CONFIGURED);
        }
        if (null === $sender) {
            $problems[] = new Problem('sender', Problem::NOT_CONFIGURED);
        }
        if (null === $template && !$parcelOverridden) {
            $problems[] = new Problem('packs', Problem::NOT_CONFIGURED);
        }

        return $problems;
    }

    /**
     * The one computed parcel (a draft without an override list): weight from the order variants when every unit has one (D5), read in the channel's
     * weight unit (P9), else from the template.
     *
     * @param \Closure(): ShippingDefaults $channelDefaults lazy, memoized channel defaults
     *
     * @return array{0: Parcel, 1: WeightSource}
     */
    private function parcel(int $shipmentId, ?ConfiguredParcelTemplate $template, \Closure $channelDefaults): array
    {
        $summary = $this->weights->summarize($shipmentId);
        $grams = $summary->isComplete()
            ? (int) round($summary->totalWeight * $channelDefaults()->weightUnit->gramsPerUnit())
            : 0;

        if ($grams > 0) {
            $weightSource = WeightSource::Variants;
        } elseif (null !== $template) {
            $grams = $template->weightGrams;
            $weightSource = WeightSource::Template;
        } else {
            $grams = 0;
            $weightSource = WeightSource::Missing;
        }

        return [
            new Parcel(
                $template->lengthCm ?? 0,
                $template->widthCm ?? 0,
                $template->heightCm ?? 0,
                $grams,
                1,
                $template->packType ?? PackType::Standard,
            ),
            $weightSource,
        ];
    }

    private function recipient(DraftSource $source, StreetAddress $address, ?string $pointId): Party
    {
        $country = strtoupper($source->countryCode);
        $postcode = $source->postcode;
        if ('PL' === $country) {
            $postcode = WireFormat::polishPostcode($postcode) ?? $postcode;
        }

        return new Party(
            trim($source->firstName . ' ' . $source->lastName),
            $address,
            $postcode,
            $source->city,
            $country,
            $source->email,
            $source->phone,
            $source->company,
            $pointId,
        );
    }

    /**
     * D12: the wire description has no Polish letters and fits the byte limit; the admin's stored
     * description goes through the same normalization as the channel template (P9). Only a cut
     * channel template warns: the admin sees the override they typed.
     *
     * @param \Closure(): ShippingDefaults $channelDefaults lazy, memoized channel defaults
     * @param list<Problem>                $problems        collects the truncation warning
     */
    private function description(string $orderNumber, ?string $override, \Closure $channelDefaults, array &$problems): string
    {
        if (null !== $override) {
            return DescriptionTemplate::fit($override);
        }

        $template = $channelDefaults()->descriptionTemplate;
        if (DescriptionTemplate::isTruncated($template, $orderNumber)) {
            $problems[] = new Problem('description', Problem::TOO_LONG, Severity::Warning);
        }

        return DescriptionTemplate::render($template, $orderNumber);
    }
}
