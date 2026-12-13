<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;
use Sylius\Resource\Model\VersionedInterface;

/**
 * Cash on delivery payout bank account of one channel (ADR-0011 D6, D7; slice P7): several per
 * channel, one default, independent of the API environment. Registered as the Sylius resource
 * "polkurier_sylius.bank_account".
 *
 * The number is stored in plain text (D7), normalised to the 26-digit NRB when valid; it is masked
 * in lists (BankAccountMask) and never logged.
 *
 * Versioned (Doctrine optimistic lock): an admin save based on an outdated version is refused (SEC-19).
 *
 * @internal
 */
interface BankAccountInterface extends ResourceInterface, TimestampableInterface, ChannelDefaultAwareInterface, VersionedInterface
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

    /** Stores WireFormat::polishBankAccount($number) when valid, else the trimmed input (blank = null); a different stored number clears the verification marker. */
    public function setNumber(?string $number): void;

    /**
     * Remembers a successful payout account verification (ADR-0022 step 6); informational, never read from the API.
     *
     * @param string   $accountKey        SubmissionAccountKey of the Polkurier account the verification ran against
     * @param int|null $statementVersion  statement version it was accepted under; null when only "already verified" was read
     * @param \DateTimeImmutable $at     when the verification was recorded
     */
    public function markVerified(string $accountKey, ?int $statementVersion, \DateTimeImmutable $at): void;

    /** Whether the account was verified against exactly this Polkurier account (another login or environment: no). */
    public function isVerifiedFor(string $accountKey): bool;

    public function getVerifiedAt(): ?\DateTimeImmutable;

    public function getVerifiedAccountKey(): ?string;

    public function getVerifiedStatementVersion(): ?int;
}
