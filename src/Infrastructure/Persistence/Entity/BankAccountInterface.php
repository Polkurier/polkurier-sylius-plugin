<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;

/**
 * Cash on delivery payout bank account of one channel (ADR-0011 D6, D7; slice P7): several per
 * channel, one default, independent of the API environment. Registered as the Sylius resource
 * "polkurier_sylius.bank_account".
 *
 * The number is stored in plain text (D7), normalised to the 26-digit NRB when valid; it is masked
 * in lists (BankAccountMask) and never logged.
 *
 * @internal
 */
interface BankAccountInterface extends ResourceInterface, TimestampableInterface, ChannelDefaultAwareInterface
{
    /**
     * @throws \LogicException when a saved account would move to another channel (an unsaved one may change)
     */
    public function setChannel(ChannelInterface $channel): void;

    /** Label shown to the admin; never sent to the API. */
    public function getName(): ?string;

    public function setName(?string $name): void;

    /** The 26-digit NRB once valid; the raw input while invalid, so the validator can report it. */
    public function getNumber(): ?string;

    /** Stores WireFormat::polishBankAccount($number) when valid, else the trimmed input (blank = null). */
    public function setNumber(?string $number): void;
}
