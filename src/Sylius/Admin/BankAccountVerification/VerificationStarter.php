<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\BeginVerificationOutcome;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ExecutionTimeLimit;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BankAccountVerificationPresenter;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Starts the payout account verification of a resolved subject: the body of the "verify" action, reusable by any
 * admin code that wants to open the flow (ADR-0021 W3, ADR-0022 D2).
 *
 * Runs BeginBankAccountVerification once with the session released (ADR-0019 PERF-07), handing it the flow already in
 * the session: on Ready the new flow is stored and the admin goes to the statement page, on Resumed the continued flow
 * is stored and the admin goes where it continues, any other outcome clears the flow. Guard refusals come from
 * VerificationGuard. In quiet mode (a caller that only offers the verification, e.g. after saving a bank account) the
 * outcomes where nothing has to be said (feature off, already verified, not configured, a refusal) leave no flash and
 * no redirect: the caller keeps its own response.
 *
 * @internal
 */
final class VerificationStarter
{
    /**
     * Three sequential read calls (`get_system_info` for the statement, `get_bank_accounts` for the account book,
     * `get_account_info` for the PIN requirement), each of at most `timeouts.total` (55 s) plus the guard's lock wait.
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
    ) {
    }

    /**
     * Begins the verification of the subject.
     *
     * @param Request                    $request  current admin request
     * @param ResolvedVerificationSubject $resolved subject from the resolver of the same kind
     * @param bool                       $quiet    true to stay silent when there is nothing to offer
     *
     * @return RedirectResponse|null the redirect to the flow's page (or, loud, to the origin); null only in quiet mode
     *                               when no flow started
     */
    public function start(Request $request, ResolvedVerificationSubject $resolved, bool $quiet = false): ?RedirectResponse
    {
        $subject = $resolved->subject;
        $account = $this->guard->accountOrReason($resolved);
        if (\is_string($account)) {
            return $quiet ? null : $this->guard->refuse($request, $resolved, $account);
        }

        // Read before the release: a matching flow is resumed with its token and counters instead of replaced.
        $current = $this->flows->load($request, $subject);

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);
        // Nothing may touch the session between the release and the use case, or its lock is held for the API calls.
        $this->sessionRelease->release();
        $report = $this->steps->begin($subject, $resolved->channelCode, $account, $current);

        $flow = \in_array($report->outcome, [BeginVerificationOutcome::Ready, BeginVerificationOutcome::Resumed], true) ? $report->flow : null;
        $this->flows->store($request, $subject, $flow);
        if (null === $flow && $quiet) {
            if (BeginVerificationOutcome::Failed === $report->outcome) {
                $this->navigator->flash($request, $this->presenter->present($report, $this->resolver->kind()));
            }

            return null;
        }
        $this->navigator->flash($request, $this->presenter->present($report, $this->resolver->kind()));

        return $this->navigator->next($subject->id(), $flow);
    }
}
