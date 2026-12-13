<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BankAccountVerificationPresenter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The checks every POST step of the payout account verification makes before it calls a use case, and the refusal
 * they end with (ADR-0021 W3, ADR-0022 D2).
 *
 * In this order: the installation keeps writes to Polkurier switched off (`order_submission.enabled`, like order
 * creation), the subject is locked (a shipment the Sylius states no longer allow to edit), the subject has no payout
 * account. A refusal clears the flow of the subject, flashes the reason and returns to the origin page. Shared by the
 * start, send and confirm actions and by VerificationStarter, one instance per kind of subject.
 *
 * @internal
 */
final class VerificationGuard
{
    /**
     * @param bool $submissionEnabled `polkurier_sylius.order_submission.enabled`
     */
    public function __construct(
        private readonly VerificationSubjectResolver $resolver,
        private readonly VerificationFlowSession $flows,
        private readonly BankAccountVerificationPresenter $presenter,
        private readonly VerificationNavigator $navigator,
        private readonly bool $submissionEnabled,
    ) {
    }

    /**
     * The account to verify, or the reason the verification must not run; no flash, no state change.
     *
     * @return PayoutAccount|BankAccountVerificationPresenter::REFUSED_* the account, or a REFUSED_* reason
     */
    public function accountOrReason(ResolvedVerificationSubject $resolved): PayoutAccount|string
    {
        if (!$this->submissionEnabled) {
            return BankAccountVerificationPresenter::REFUSED_SUBMISSION_DISABLED;
        }

        return $resolved->refusal
            ?? $this->resolver->payoutAccount($resolved)
            ?? BankAccountVerificationPresenter::REFUSED_MISSING_ACCOUNT;
    }

    /**
     * Ends the request with a refusal: drops the flow, flashes the reason, returns to the origin page.
     *
     * @param BankAccountVerificationPresenter::REFUSED_* $reason why the verification must not run
     */
    public function refuse(Request $request, ResolvedVerificationSubject $resolved, string $reason): RedirectResponse
    {
        $this->flows->clear($request, $resolved->subject);
        $this->navigator->flash($request, $this->presenter->refusal($reason, $this->resolver->kind()));

        return $this->navigator->toOrigin($resolved->subject->id());
    }
}
