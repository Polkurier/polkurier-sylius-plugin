<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubject;

/**
 * What a VerificationSubjectResolver found for one request: the subject, the channel whose Polkurier account is used
 * and, when the subject cannot be verified right now, the reason (ADR-0022 D2).
 *
 * `$source` is the loaded entity (a Sylius shipment or a local bank account); only the resolver that produced it
 * reads it back, to build the payout account and the page header.
 *
 * @internal
 */
final readonly class ResolvedVerificationSubject
{
    /**
     * @param \Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BankAccountVerificationPresenter::REFUSED_*|null $refusal reason the verification cannot run, null when it can
     */
    public function __construct(
        public VerificationSubject $subject,
        public string $channelCode,
        public ?string $refusal,
        public object $source,
    ) {
    }
}
