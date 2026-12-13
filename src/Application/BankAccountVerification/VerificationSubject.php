<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * The entity a payout account verification belongs to: a shipment or a local bank account (ADR-0021 W3).
 *
 * A small value object of the Application layer passed by the admin adapters to BeginBankAccountVerification and
 * ConfirmBankAccountVerification. A shipment subject is bound to the shipment's refusal signal and attempt log;
 * a bank account subject has neither, so those checks and the attempt row are skipped for it. The id is the
 * local id of the subject, not a Polkurier id; it also names the key of the log context (logKey()).
 *
 * @internal
 */
final readonly class VerificationSubject
{
    private function __construct(
        private VerificationSubjectKind $kind,
        private int $id,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     */
    public static function shipment(int $id): self
    {
        return new self(VerificationSubjectKind::Shipment, $id);
    }

    /**
     * @param int $id id of the local BankAccount entity
     */
    public static function bankAccount(int $id): self
    {
        return new self(VerificationSubjectKind::BankAccount, $id);
    }

    public function kind(): VerificationSubjectKind
    {
        return $this->kind;
    }

    public function id(): int
    {
        return $this->id;
    }

    /**
     * Key under which the id appears in the log context: `shipment_id` or `bank_account_id`.
     */
    public function logKey(): string
    {
        return match ($this->kind) {
            VerificationSubjectKind::Shipment => 'shipment_id',
            VerificationSubjectKind::BankAccount => 'bank_account_id',
        };
    }

    public function isShipment(): bool
    {
        return VerificationSubjectKind::Shipment === $this->kind;
    }
}
