<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Shipment\AutoShipRule;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\DescriptionTemplate;
use Polkurier\SyliusPlugin\Domain\Shipment\InsuranceDefaultMode;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Domain\Shipment\WeightUnit;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent shipping defaults of a channel (table polkurier_channel_shipping_defaults, ADR-0011 P9).
 *
 * The channel is a unique foreign key with ON DELETE CASCADE, so the row disappears with the channel
 * and never moves to another one once saved. Written by the admin panel; the shipment draft reads it
 * as scalars through the repository (DoctrineShippingConfiguration), never as this entity. A new row
 * starts with the built-in values, so saving the form unchanged keeps the pre-P9 behaviour. The carrier logo switch
 * (ADR-0020) is the one field read by the shop instead of the draft, through the mapping repository.
 *
 * The version (OptimisticLockVersionTrait) is a Doctrine optimistic lock (SEC-19): the admin form posts the version
 * it was opened with, so a save based on values another administrator has meanwhile changed fails instead of
 * silently overwriting them.
 *
 * @internal
 */
class ChannelShippingDefaults implements ChannelShippingDefaultsInterface
{
    use OptimisticLockVersionTrait;
    use TimestampableTrait;

    private ?int $id = null;

    private ?ChannelInterface $channel = null;

    private WeightUnit $weightUnit = WeightUnit::Kilogram;

    private ?string $descriptionTemplate = DescriptionTemplate::DEFAULT;

    private InsuranceDefaultMode $insuranceMode = InsuranceDefaultMode::None;

    private ?int $insuranceAmountMinor = null;

    private ?CodSettlement $codSettlement = null;

    private ?CodReturn $codReturn = null;

    private ?CoverAddressInterface $coverAddress = null;

    /** @var list<string>|null */
    private ?array $defaultServices = null;

    private bool $carrierLogosEnabled = false;

    private bool $customerTrackingEnabled = false;

    /** @var list<string>|null */
    private ?array $customerStatusEmails = null;

    private ?\DateTimeImmutable $customerStatusEmailsSince = null;

    private ?AutoShipRule $autoShipRule = null;

    private ?\DateTimeImmutable $autoShipSince = null;

    private bool $autoShipEmail = true;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannel(): ?ChannelInterface
    {
        return $this->channel;
    }

    public function setChannel(ChannelInterface $channel): void
    {
        // Only saved defaults are fixed; unsaved ones are a draft the admin form may re-target.
        if (null !== $this->id && null !== $this->channel && $this->channel !== $channel) {
            throw new \LogicException('Channel shipping defaults cannot be moved to another channel.');
        }

        $this->channel = $channel;
    }

    public function getWeightUnit(): WeightUnit
    {
        return $this->weightUnit;
    }

    public function setWeightUnit(WeightUnit $weightUnit): void
    {
        $this->weightUnit = $weightUnit;
    }

    public function getDescriptionTemplate(): ?string
    {
        return $this->descriptionTemplate;
    }

    public function setDescriptionTemplate(?string $descriptionTemplate): void
    {
        $this->descriptionTemplate = $descriptionTemplate;
    }

    public function getInsuranceMode(): InsuranceDefaultMode
    {
        return $this->insuranceMode;
    }

    public function setInsuranceMode(InsuranceDefaultMode $insuranceMode): void
    {
        $this->insuranceMode = $insuranceMode;
    }

    public function getInsuranceAmountMinor(): ?int
    {
        return $this->insuranceAmountMinor;
    }

    public function setInsuranceAmountMinor(?int $insuranceAmountMinor): void
    {
        $this->insuranceAmountMinor = $insuranceAmountMinor;
    }

    public function getCodSettlement(): CodSettlement
    {
        return $this->codSettlement ?? CodSettlement::DEFAULT;
    }

    public function setCodSettlement(CodSettlement $codSettlement): void
    {
        $this->codSettlement = $codSettlement;
    }

    public function getCodReturn(): CodReturn
    {
        return $this->codReturn ?? CodReturn::DEFAULT;
    }

    public function setCodReturn(CodReturn $codReturn): void
    {
        $this->codReturn = $codReturn;
    }

    public function getCoverAddress(): ?CoverAddressInterface
    {
        return $this->coverAddress;
    }

    public function setCoverAddress(?CoverAddressInterface $coverAddress): void
    {
        $this->coverAddress = $coverAddress;
    }

    public function getDefaultServices(): array
    {
        return $this->defaultServices ?? [];
    }

    public function setDefaultServices(array $codes): void
    {
        $this->defaultServices = [] === $codes ? null : array_values($codes);
    }

    public function isCarrierLogosEnabled(): bool
    {
        return $this->carrierLogosEnabled;
    }

    public function setCarrierLogosEnabled(bool $enabled): void
    {
        $this->carrierLogosEnabled = $enabled;
    }

    public function isCustomerTrackingEnabled(): bool
    {
        return $this->customerTrackingEnabled;
    }

    public function setCustomerTrackingEnabled(bool $enabled): void
    {
        $this->customerTrackingEnabled = $enabled;
    }

    public function getCustomerStatusEmails(): array
    {
        return $this->customerStatusEmails ?? [];
    }

    public function setCustomerStatusEmails(array $codes, ?\DateTimeImmutable $at = null): void
    {
        $chosen = [];
        foreach (PolkurierOrderStatus::customerEmailStatuses() as $status) {
            if (in_array($status->value, $codes, true)) {
                $chosen[] = $status->value;
            }
        }
        if ($chosen === $this->getCustomerStatusEmails()) {
            return;
        }
        $this->customerStatusEmails = [] === $chosen ? null : $chosen;
        $this->customerStatusEmailsSince = [] === $chosen ? null : ($at ?? new \DateTimeImmutable());
    }

    public function getCustomerStatusEmailsSince(): ?\DateTimeImmutable
    {
        return $this->customerStatusEmailsSince;
    }

    public function getAutoShipRule(): ?AutoShipRule
    {
        return $this->autoShipRule;
    }

    public function setAutoShipRule(?AutoShipRule $rule, ?\DateTimeImmutable $at = null): void
    {
        if ($rule === $this->autoShipRule) {
            return;
        }
        $this->autoShipRule = $rule;
        $this->autoShipSince = null === $rule ? null : ($at ?? new \DateTimeImmutable());
    }

    public function getAutoShipSince(): ?\DateTimeImmutable
    {
        return $this->autoShipSince;
    }

    public function isAutoShipEmail(): bool
    {
        return $this->autoShipEmail;
    }

    public function setAutoShipEmail(bool $send): void
    {
        $this->autoShipEmail = $send;
    }
}
