<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent cash on delivery payout bank account of a channel (table polkurier_bank_account, ADR-0011 D6, D7).
 *
 * Bound to its channel by a foreign key and removed with it; a saved account never changes its channel.
 * Written by the admin panel, read by the shipment draft through the repository. The number is plain
 * text in the database (D7) and is the merchant's financial data: it is masked in lists and never logged.
 *
 * The version (OptimisticLockVersionTrait) is a Doctrine optimistic lock (SEC-19): the admin form posts the version
 * it was opened with, so a save based on values another administrator has meanwhile changed fails instead of
 * silently overwriting them.
 *
 * @internal
 */
class BankAccount implements BankAccountInterface
{
    use OptimisticLockVersionTrait;
    use TimestampableTrait;

    private ?int $id = null;

    private ?ChannelInterface $channel = null;

    private ?string $name = null;

    private ?string $number = null;

    /** True or null, never false: the unique (channel, marker) index allows many nulls. */
    private ?bool $defaultMarker = null;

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
        // Only a saved account is fixed; an unsaved one is a draft the admin form may re-target.
        if (null !== $this->id && null !== $this->channel && $this->channel !== $channel) {
            throw new \LogicException('A bank account cannot be moved to another channel.');
        }

        $this->channel = $channel;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getNumber(): ?string
    {
        return $this->number;
    }

    public function setNumber(?string $number): void
    {
        $trimmed = null === $number ? '' : trim($number);
        $this->number = '' === $trimmed ? null : (WireFormat::polishBankAccount($trimmed) ?? $trimmed);
    }

    public function isDefault(): bool
    {
        return true === $this->defaultMarker;
    }

    public function setDefault(bool $default): void
    {
        $this->defaultMarker = $default ? true : null;
    }
}
