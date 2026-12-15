<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationFlowSession;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationNavigator;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationSteps;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationSubjectResolver;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BankAccountVerificationPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

/**
 * Admin action "send the verification code" of the payout account verification (ADR-0021 W3, ADR-0022 D2).
 *
 * POST only, administrators only, CSRF token bound to the subject (shipment or bank account,
 * VerificationSubjectResolver). Posted from the statement page (checkbox
 * `statement_accepted`) and from the code page (a new code after expiry, or `resend=1` for the open token's code).
 * Reads only those two fields; an unticked or missing checkbox is passed on as not accepted and the use case sends
 * nothing. The flow comes from the session, the account from the local state of the subject. Runs
 * SendVerificationCode once with the session released, stores or clears the flow it returns when it differs from the
 * loaded one (VerificationFlowSession::storeIfChanged()), flashes the outcome and redirects to the code page, the
 * statement page or the origin page (VerificationNavigator). One class, two service definitions, one per kind of subject.
 *
 * @internal
 */
final class SendBankAccountVerificationCodeAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::BANK_VERIFICATION_SEND_PREFIX;

    /** One call (`two_factor_token_register` or `two_factor_token_resend`) of at most 55 s plus the guard's lock wait. */
    public const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly VerificationSubjectResolver $resolver,
        private readonly VerificationGuard $guard,
        private readonly VerificationSteps $steps,
        private readonly VerificationFlowSession $flows,
        private readonly BankAccountVerificationPresenter $presenter,
        private readonly VerificationNavigator $navigator,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        if (!$request->isMethod('POST')) {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $resolved = $this->resolver->forPost($request, $id, self::CSRF_TOKEN_PREFIX);
        $account = $this->guard->accountOrReason($resolved);
        if (\is_string($account)) {
            return $this->guard->refuse($request, $resolved, $account);
        }

        $subject = $resolved->subject;
        $flow = $this->flows->load($request, $subject);
        $accepted = '1' === $request->request->get('statement_accepted');
        $resend = '1' === $request->request->get('resend');

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);
        $this->sessionRelease->release();
        $report = $this->steps->send($flow, $resolved->channelCode, $account, $accepted, $resend);

        // Another tab may have stored a newer flow while the session was released: only a changed flow is written.
        $next = $this->flows->storeIfChanged($request, $subject, $flow, $report->flow);
        $this->navigator->flash($request, $this->presenter->present($report, $subject->kind()));

        return $this->navigator->next($id, $next);
    }
}
