<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * The latest bank-account event of a shipment, read from its attempt rows for the draft page (ADR-0021 W3).
 *
 * The account key says which Polkurier account (environment, URL, login) the refusal or verification came from, so
 * a verification is offered only against the same account.
 *
 * @internal
 */
final class BankAccountSignal
{
    /**
     * @param BankAccountSignalKind $kind       refusal 35, refusal 36 or a successful verification
     * @param string|null           $accountKey SubmissionAccountKey stored on the row, when present
     * @param \DateTimeImmutable    $at         when the row's outcome was known
     */
    public function __construct(
        public readonly BankAccountSignalKind $kind,
        public readonly ?string $accountKey,
        public readonly \DateTimeImmutable $at,
    ) {
    }
}
