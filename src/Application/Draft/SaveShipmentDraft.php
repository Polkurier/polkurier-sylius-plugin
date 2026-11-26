<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;
use Polkurier\SyliusPlugin\Application\Port\ShippingConfiguration;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldDefinition;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;

/**
 * Stores the admin's edits of a shipment draft (ADR-0011 D3, P6).
 *
 * Application layer use case between the admin edit action and ShipmentDraftStore: checks that the
 * chosen sender, COD bank account and label address template belong to the order's channel, validates the COD amount and
 * insurance, normalizes the description, and binds the changed recipient fields to the current order recipient data.
 * The insurance is stored as given: null inherits the
 * channel default, 0 is an explicit "no insurance" (P9). The parcel with its shipment type, the description, the
 * insurance, the additional services, the recipient and the cash on delivery are always submitted
 * (ADR-0014 D10, W2b-2, W2b-3 and W3): a value equal to the inherited one (InheritedDraftValues) is not an override and is
 * not stored, so an untouched form stores nothing and typing the inherited value back removes the override. The
 * recipient is compared field by field (InheritedDraftValues::recipientChanges()); only the differing fields are stored,
 * as a RecipientOverride bound to the current order with RecipientFingerprint, after RecipientEditRules found no bad
 * format in them. The street is compared part by part with the parser output of the order street, so another split of
 * the same line is a correction. A switched off cash on delivery is stored without
 * the ignored amount and account. The courier pickup and the recipient point are not part of the form: the stored
 * pickup choice (P10) and admin point (P11) are kept. A stored draft left with nothing to keep is discarded, the same
 * way "Restore" of its last section does. The chosen service (ADR-0014 W6) is stored as its code, and not at all when it
 * is the shipping method mapping's; nothing else is cleared when it changes (W6-D4): the draft reports what no longer
 * fits the new service. Collaborates with ShipmentDraftStore, ShippingConfiguration,
 * RecipientEditRules and RecipientFingerprint.
 *
 * @internal
 */
final class SaveShipmentDraft
{
    public function __construct(
        private readonly ShipmentDraftStore $store,
        private readonly ShippingConfiguration $configuration,
        private readonly RecipientEditRules $recipientRules = new RecipientEditRules(),
    ) {
    }

    /**
     * @param DraftSource $source          current order data; supplies the channel and the recipient data to fingerprint
     * @param DraftEdit   $edit            the submitted form
     * @param int|null    $expectedVersion version the admin edited; null when no draft was stored yet
     * @param InheritedDraftValues $inherited values the draft inherits for the always submitted sections; computed on
     *                                        the server from the stored overrides without those sections
     *
     * The stored pickup choice and admin recipient point are kept; they are read only when a draft was
     * stored before.
     *
     * An edit that changes nothing stores nothing (ADR-0014 W2a): an untouched form on a draft that was never
     * stored (e.g. "save and quote" right after opening the page) does not turn the draft "edited", and the same
     * overrides as the stored version do not bump that version. A section equal to its inherited value counts as unchanged.
     * An edit that leaves a stored draft without any override, pickup or recipient point deletes the draft (ADR-0014
     * W2b-3 P4), like "Restore" of its last section, so no empty row stays behind.
     *
     * @return DraftSaveOutcome Unchanged when nothing was written, Saved when the overrides were stored under a new
     *                          version, Discarded when the stored draft was deleted
     *
     * @throws InvalidDraftEditException when the sender, COD bank account or label address is not of the order's channel, the
     *                                   COD amount is not positive, the parcel list is empty or over the row limit, the insurance is negative, a corrected street has no
     *                                   street name or a part over the wire limit, or a carrier field has a bad name or value
     *                                   (control characters, invalid UTF-8, over the byte limit), or the service code has
     *                                   not the shape of a Polkurier service code; nothing is saved
     * @throws DraftConflictException    when the stored draft changed meanwhile
     */
    public function __invoke(DraftSource $source, DraftEdit $edit, ?int $expectedVersion, InheritedDraftValues $inherited): DraftSaveOutcome
    {
        if (null !== $edit->senderId && null === $this->configuration->senderOf($source->channelCode, $edit->senderId)) {
            throw new InvalidDraftEditException('senderId');
        }

        // An amount or account sent with cash on delivery switched off is ignored, so only an enabled one is checked.
        $cod = $edit->cod;
        // An effective return method (chosen or the channel's) that needs no account drops it on save (ADR-0014 W4-D5,
        // W4c), so it is not checked either.
        if (true === $cod?->enabled && null !== $cod->bankAccountId && ($cod->return ?? $inherited->codReturn)->requiresBankAccount() &&
            null === $this->configuration->bankAccountOf($source->channelCode, $cod->bankAccountId)) {
            throw new InvalidDraftEditException('codBankAccountId');
        }
        $coverAddress = $edit->coverAddress;
        if (true === $coverAddress?->enabled &&
            (null === $coverAddress->addressId || null === $this->configuration->coverAddressOf($source->channelCode, $coverAddress->addressId))) {
            throw new InvalidDraftEditException('coverAddressId');
        }
        if (true === $cod?->enabled && null !== $cod->amountMinor && $cod->amountMinor <= 0) {
            throw new InvalidDraftEditException('codAmount');
        }
        if (null !== $edit->insuranceMinor && $edit->insuranceMinor < 0) {
            throw new InvalidDraftEditException('insurance');
        }

        $additionalFields = self::cleanFields($edit->additionalFields);

        // The admin adapter limits the choice to the offered services; here only the shape is checked. The mapping's own
        // service is no override (ADR-0014 W6-D2), so choosing it again returns the draft to the mapping.
        $serviceCode = $edit->serviceCode;
        if (null !== $serviceCode && !Carrier::isValidCode($serviceCode)) {
            throw new InvalidDraftEditException('serviceCode');
        }
        if (null !== $serviceCode && $inherited->sameService($serviceCode)) {
            $serviceCode = null;
        }

        $description = null !== $edit->description ? trim($edit->description) : null;
        if ('' === $description || (null !== $description && $inherited->sameDescription($description))) {
            $description = null;
        }
        // The form always submits the list; an empty or over-long one is a forged post, not an override (ADR-0014 W5-D3).
        if (null !== $edit->parcels && ([] === $edit->parcels || count($edit->parcels) > WireLimits::PARCEL_MAX_ROWS)) {
            throw new InvalidDraftEditException('parcels');
        }
        $parcels = null !== $edit->parcels && !$inherited->sameParcels($edit->parcels) ? $edit->parcels : null;
        $shipmentType = null !== $edit->shipmentType && !$inherited->sameShipmentType($edit->shipmentType) ? $edit->shipmentType : null;
        $insuranceMinor = null !== $edit->insuranceMinor && !$inherited->sameInsurance($edit->insuranceMinor) ? $edit->insuranceMinor : null;
        $additionalServices = null !== $edit->additionalServices && !$inherited->sameServices($edit->additionalServices)
            ? self::wholeList($edit->additionalServices)
            : null;

        // Only the recipient fields differing from the order are an override, bound to the current order data. An
        // untouched field drops a stored stale override instead of binding it to the current data (ADR-0014 W2b-3 S1);
        // a still valid override submitted unchanged is stored again with the current fingerprint, which turns a
        // legacy street correction fingerprint into an r2 one (one-off version bump, W3-D2).
        $recipient = null;
        $changes = null !== $edit->recipient ? $inherited->recipientChanges($edit->recipient) : null;
        if (null !== $changes) {
            $violation = $this->recipientRules->violations($inherited->recipient, $changes)[0] ?? null;
            if (null !== $violation) {
                throw new InvalidDraftEditException($violation['field']);
            }
            $recipient = new RecipientOverride(
                RecipientFingerprint::of($source),
                $changes->person,
                $changes->company,
                $changes->street,
                $changes->postcode,
                $changes->city,
                $changes->phone,
                $changes->email,
            );
        }

        $cod = null !== $cod ? $inherited->codChanges($cod) : null;

        // Kept from the stored draft, read only when one was stored before; the expected version
        // guarantees it is the one the admin saw, because a newer draft makes the save fail.
        $storedDraft = null !== $expectedVersion ? $this->store->find($source->shipmentId) : null;
        $stored = $storedDraft?->overrides;

        $overrides = new DraftOverrides(
            senderId: $edit->senderId,
            shipmentType: $shipmentType,
            parcels: $parcels,
            description: $description,
            recipient: $recipient,
            cod: $cod,
            insuranceMinor: $insuranceMinor,
            pickup: $stored?->pickup,
            recipientPoint: $stored?->recipientPoint,
            coverAddress: $coverAddress,
            additionalServices: $additionalServices,
            additionalFields: $additionalFields,
            serviceCode: $serviceCode,
        );
        if (null === $expectedVersion && $overrides->isEmpty()) {
            // Nothing to store; a draft stored meanwhile by someone else is still a conflict, as a real save would report.
            if (null !== $this->store->find($source->shipmentId)) {
                throw new DraftConflictException();
            }

            return DraftSaveOutcome::Unchanged;
        }
        // Saving the same overrides again would only bump the version and break other admins' forms.
        if (null !== $storedDraft && $storedDraft->version === $expectedVersion && $storedDraft->overrides->equals($overrides)) {
            return DraftSaveOutcome::Unchanged;
        }
        // Nothing left to keep (the pickup and recipient point count, as isEmpty() checks them): delete the draft. The
        // store checks the version, so a draft changed meanwhile is still a conflict.
        if (null !== $expectedVersion && $overrides->isEmpty()) {
            $this->store->discard($source->shipmentId, $expectedVersion);

            return DraftSaveOutcome::Discarded;
        }

        $this->store->save($source->shipmentId, $overrides, $expectedVersion);

        return DraftSaveOutcome::Saved;
    }

    /**
     * Carrier field values trimmed, empty ones dropped (an empty input means "not entered").
     *
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     *
     * @throws InvalidDraftEditException when a name or value cannot be sent to the API
     */
    private static function cleanFields(array $fields): array
    {
        $clean = [];
        foreach ($fields as $name => $value) {
            $name = (string) $name;
            if (1 !== preg_match(AdditionalFieldDefinition::NAME_PATTERN, $name)) {
                throw new InvalidDraftEditException('additionalFields');
            }
            $value = trim($value);
            if ('' === $value) {
                continue;
            }
            if (strlen($value) > WireLimits::ADDITIONAL_FIELD_VALUE_MAX_BYTES || 1 !== preg_match('/^[^\p{C}]+$/u', $value)) {
                throw new InvalidDraftEditException('additionalFields');
            }
            $clean[$name] = $value;
        }

        return $clean;
    }

    /**
     * Services without duplicates, in whitelist order, so that the same choice is always stored the same way.
     *
     * @param list<AdditionalService> $services
     *
     * @return list<AdditionalService>
     */
    private static function wholeList(array $services): array
    {
        return array_values(array_filter(
            AdditionalService::cases(),
            static fn (AdditionalService $case): bool => in_array($case, $services, true),
        ));
    }
}
