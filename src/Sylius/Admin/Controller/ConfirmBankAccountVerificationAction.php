<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationFlowSession;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationNavigator;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationSteps;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationSubjectResolver;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BankAccountVerificationPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "confirm" of the payout account verification: submits the ownership statement with the two-factor
 * code and, when the account needs it, the bank account PIN (ADR-0021 W3, ADR-0022 D2).
 *
 * POST only, administrators only, CSRF token bound to the subject (shipment or bank account,
 * VerificationSubjectResolver). The code and the PIN exist only in this request's body: they are handed to ConfirmBankAccountVerification and never stored, flashed, rendered or logged,
 * and the profiler (when installed) is disabled first so they do not land in `var/cache/<env>/profiler`. The flow
 * comes from the session, the account from the local state of the subject. Runs the use case once with the session
 * released, stores or clears the returned flow when it differs from the loaded one
 * (VerificationFlowSession::storeIfChanged()), flashes the outcome and redirects to the code page, the statement page
 * or the origin page (VerificationNavigator). A verified account never creates the order by itself. One class, two
 * service definitions, one per kind of subject.
 *
 * @internal
 */
final class ConfirmBankAccountVerificationAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::BANK_VERIFICATION_CONFIRM_PREFIX;

    /**
     * Up to three sequential calls (`get_bank_accounts` under the lock, `save_bank_account`, and a control
     * `get_bank_accounts` when the save was uncertain), each of at most `timeouts.total` (55 s) plus the guard's lock wait.
     */
    public const TIME_LIMIT_SECONDS = 200;

    public function __construct(
        private readonly VerificationSubjectResolver $resolver,
        private readonly VerificationGuard $guard,
        private readonly VerificationSteps $steps,
        private readonly VerificationFlowSession $flows,
        private readonly BankAccountVerificationPresenter $presenter,
        private readonly VerificationNavigator $navigator,
        private readonly LiveSessionRelease $sessionRelease,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ?Profiler $profiler = null,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        // First, before anything can fail: a collected profile would keep the posted code and PIN on disk.
        $this->profiler?->disable();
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
        $code = trim((string) $request->request->get('code'));
        $pin = (string) $request->request->get('pin');
        $adminUserId = AdminActor::idFrom($this->tokenStorage);

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);
        $this->sessionRelease->release();
        $report = $this->steps->confirm($subject, $flow, $resolved->channelCode, $account, $code, '' === $pin ? null : $pin, $adminUserId);

        // Another tab may have stored a newer flow while the session was released: only a changed flow is written.
        $next = $this->flows->storeIfChanged($request, $subject, $flow, $report->flow);
        $this->navigator->flash($request, $this->presenter->present($report, $subject->kind()));

        return $this->navigator->next($id, $next);
    }
}
