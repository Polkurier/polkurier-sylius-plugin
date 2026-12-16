<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Shipment\AutoShipRule;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\InsuranceDefaultMode;
use Polkurier\SyliusPlugin\Domain\Shipment\WeightUnit;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;
use Sylius\Resource\Model\VersionedInterface;

/**
 * Shipping defaults of one channel (ADR-0011 D5, D12, slice P9): the unit of the variant weights, the
 * contents description template and the default insurance of shipment drafts. Registered as the
 * Sylius resource "polkurier_sylius.shipping_defaults"; at most one row per channel, and a channel
 * without a row uses the built-in defaults.
 *
 * Versioned (Doctrine optimistic lock): an admin save based on an outdated version is refused (SEC-19).
 *
 * @internal
 */
interface ChannelShippingDefaultsInterface extends ResourceInterface, TimestampableInterface, VersionedInterface
{
    public function getChannel(): ?ChannelInterface;

    /**
     * @throws \LogicException when saved defaults would move to another channel
     */
    public function setChannel(ChannelInterface $channel): void;

    public function getWeightUnit(): WeightUnit;

    public function setWeightUnit(WeightUnit $weightUnit): void;

    public function getDescriptionTemplate(): ?string;

    public function setDescriptionTemplate(?string $descriptionTemplate): void;

    public function getInsuranceMode(): InsuranceDefaultMode;

    public function setInsuranceMode(InsuranceDefaultMode $insuranceMode): void;

    /** Fixed declared value in grosze; meaningful only with InsuranceDefaultMode::Fixed. */
    public function getInsuranceAmountMinor(): ?int;

    public function setInsuranceAmountMinor(?int $insuranceAmountMinor): void;

    /**
     * Cash on delivery settlement term the channel's drafts inherit (ADR-0014 W4c); the built-in term
     * when none was chosen (stored as NULL), so reading never yields null.
     */
    public function getCodSettlement(): CodSettlement;

    public function setCodSettlement(CodSettlement $codSettlement): void;

    /**
     * Cash on delivery return method the channel's drafts inherit (ADR-0014 W4c); the built-in method
     * when none was chosen (stored as NULL). Any method is allowed: the bank account is required only
     * for a bank transfer.
     */
    public function getCodReturn(): CodReturn;

    public function setCodReturn(CodReturn $codReturn): void;

    /**
     * Label address template the channel's drafts inherit (ADR-0011 P11a); null after installation, so
     * the paid `COVER_ADDRESS_SENDER` service is never ordered without the admin choosing it. Must
     * belong to the same channel (checked by the admin form).
     */
    public function getCoverAddress(): ?CoverAddressInterface;

    public function setCoverAddress(?CoverAddressInterface $coverAddress): void;

    /**
     * Additional services the channel's drafts inherit (ADR-0011 P13 S2) as `courierservice` codes; empty
     * after installation, so a paid service is never ordered without the admin choosing it. Only channel
     * default candidates are allowed (checked by the admin form).
     *
     * @return list<string>
     */
    public function getDefaultServices(): array;

    /**
     * @param list<string> $codes stored as NULL when empty
     */
    public function setDefaultServices(array $codes): void;

    /**
     * Whether the shop's shipping step and checkout order summary of this channel show the carrier logo next to
     * shipping methods mapped to a Polkurier service (ADR-0020). The only field that does not feed shipment drafts; off after
     * installation and for a channel without a row, so an upgrade never changes the checkout unasked.
     */
    public function isCarrierLogosEnabled(): bool;

    public function setCarrierLogosEnabled(bool $enabled): void;

    /**
     * Whether the customer account order page of this channel's orders shows the Polkurier status, waybill numbers and
     * tracking link of each shipment (ADR-0025 K2). Like the carrier logos it concerns the shop, not the shipment drafts;
     * off after installation and for a channel without a row, so an upgrade never shows customers anything unasked.
     */
    public function isCustomerTrackingEnabled(): bool;

    public function setCustomerTrackingEnabled(bool $enabled): void;

    /**
     * The Polkurier status codes this channel e-mails its customers about (ADR-0027 K2, K3), in the canonical order of
     * PolkurierOrderStatus::customerEmailStatuses(). Empty after installation and for a channel without a row: an upgrade
     * never e-mails customers unasked.
     *
     * @return list<string>
     */
    public function getCustomerStatusEmails(): array;

    /**
     * Replaces the status list. Codes that may not be e-mailed are dropped and duplicates removed. When the list changes,
     * the "since" date moves to $at, so only status changes observed from then on are e-mailed (K9); an empty list clears
     * it. Saving the same list again changes nothing.
     *
     * @param array<mixed>            $codes status codes chosen by the admin
     * @param \DateTimeImmutable|null $at    when the change takes effect; now when null
     */
    public function setCustomerStatusEmails(array $codes, ?\DateTimeImmutable $at = null): void;

    /**
     * When the status list was last changed (ADR-0027 K9); null when the channel e-mails nothing.
     */
    public function getCustomerStatusEmailsSince(): ?\DateTimeImmutable;

    /**
     * When the plugin marks the Sylius shipment of this channel as shipped (ADR-0034 M1); null = never. Null after
     * installation and for a channel without a row: an upgrade never ships anything unasked.
     */
    public function getAutoShipRule(): ?AutoShipRule;

    /**
     * Replaces the rule. When it changes, the "since" date moves to $at, so only orders created or statuses changed from
     * then on are acted upon (M8); null clears it. Saving the same rule again changes nothing.
     *
     * @param AutoShipRule|null       $rule the rule chosen by the admin; null = never
     * @param \DateTimeImmutable|null $at   when the change takes effect; now when null
     */
    public function setAutoShipRule(?AutoShipRule $rule, ?\DateTimeImmutable $at = null): void;

    /**
     * When the rule was last changed (ADR-0034 M8); null while the rule is never.
     */
    public function getAutoShipSince(): ?\DateTimeImmutable;

    /**
     * Whether the automatic ship sends the Sylius shipment confirmation e-mail to the customer (ADR-0034 M3); true by
     * default, like the "Ship" button of the admin panel. Meaningless while the rule is never.
     */
    public function isAutoShipEmail(): bool;

    public function setAutoShipEmail(bool $send): void;
}
