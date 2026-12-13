<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubject;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Submission\ConfirmationTarget;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmBankAccountVerificationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\SendBankAccountVerificationCodeAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BankAccountVerificationPresenter;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Renders the two GET pages of the payout account verification, the statement page and the code page (ADR-0021 W3,
 * ADR-0010: plain forms, no own JavaScript; ADR-0013: a GET never calls the Polkurier API).
 *
 * Shared by ShowBankAccountStatementAction and ShowBankAccountVerificationCodeAction, one instance per kind of
 * subject (shipment draft or local bank account, ADR-0022 D2). Reads only local state: the subject and its payout
 * account (through the VerificationSubjectResolver), the flow in the session and the channel's active profile (for the
 * environment and host banner). A page is shown only while the subject can be verified (a shipment draft is editable),
 * the flow is live, the subject still has a payout account and the channel still uses the account and transport the
 * flow started with; otherwise the flow is cleared and the admin returns to the origin page (the draft or the list of
 * bank accounts) with a flash. The code page needs an accepted statement and sends back to the statement page without
 * one. Responses are private and no-store; the page shows only the masked account number.
 *
 * @internal
 */
final class VerificationPageRenderer
{
    public const STATEMENT = 'statement';

    public const CODE = 'code';

    public function __construct(
        private readonly VerificationSubjectResolver $resolver,
        private readonly VerificationFlowSession $flows,
        private readonly ApiProfileProvider $profiles,
        private readonly BankAccountVerificationPresenter $presenter,
        private readonly VerificationNavigator $navigator,
        private readonly Environment $twig,
        private readonly ClockInterface $clock,
        private readonly string $transport,
    ) {
    }

    /**
     * The page, or a redirect when the flow cannot continue on it.
     *
     * @param Request                    $request current admin request
     * @param int                        $id      id of the shipment or of the bank account
     * @param self::STATEMENT|self::CODE $page    which page to render
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException when the user is not an administrator
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException     when the subject does not exist
     */
    public function render(Request $request, int $id, string $page): Response
    {
        $resolved = $this->resolver->forRead($id);
        $subject = $resolved->subject;
        if (null !== $resolved->refusal) {
            return $this->leave($request, $subject, $resolved->refusal);
        }

        $now = $this->clock->now();
        $flow = $this->flows->load($request, $subject);
        if (null === $flow || $flow->isExpired($now)) {
            return $this->leave($request, $subject, BankAccountVerificationPresenter::REFUSED_FLOW_MISSING);
        }

        $account = $this->resolver->payoutAccount($resolved);
        if (null === $account) {
            return $this->leave($request, $subject, BankAccountVerificationPresenter::REFUSED_MISSING_ACCOUNT);
        }

        $simulated = ApiTransport::isSimulated($this->transport);
        $profile = $this->profile($resolved->channelCode);
        if (null === $profile || !hash_equals($flow->target, ConfirmationTarget::key($profile, $simulated))) {
            return $this->leave($request, $subject, BankAccountVerificationPresenter::REFUSED_ACCOUNT_CHANGED);
        }
        if (self::CODE === $page && !$flow->accepted) {
            return $this->navigator->toStatement($id);
        }

        $live = $flow->hasLiveChallenge($now) && !$flow->isChallengeExhausted();
        $response = new Response($this->twig->render('@PolkurierSyliusPlugin/admin/bank_account_verification/' . $page . '.html.twig', [
            'header' => $this->resolver->header($resolved),
            'cancel_url' => $this->navigator->originUrl($id),
            'send_url' => $this->navigator->sendUrl($id),
            'confirm_url' => $this->navigator->confirmUrl($id),
            'flow' => $flow,
            'environment' => $profile->getEnvironment(),
            'host' => $profile->getHost(),
            'simulated' => $simulated,
            // Rendered only through the polkurier_sylius_mask_bank_account filter.
            'account_number' => $account->number,
            'account_name' => $account->name,
            // The book keeps only the first characters of a name: the new book entry is announced under the cut name.
            'book_name' => $account->bookName(),
            'book_name_shortened' => $account->isBookNameShortened(),
            'book_name_limit' => WireLimits::BANK_ACCOUNT_BOOK_NAME_MAX_LENGTH,
            'challenge_live' => $live,
            'challenge_expires_at' => $live ? $flow->challengeExpiresAt : null,
            'challenge_seconds_left' => $live && null !== $flow->challengeExpiresAt ? max(0, $flow->challengeExpiresAt->getTimestamp() - $now->getTimestamp()) : 0,
            'can_resend' => $live && $flow->canResend($now),
            'resend_wait_seconds' => $live ? $flow->resendWaitSeconds($now) : 0,
            'send_csrf_token_id' => $this->resolver->csrfTokenId(SendBankAccountVerificationCodeAction::CSRF_TOKEN_PREFIX, $id),
            'confirm_csrf_token_id' => $this->resolver->csrfTokenId(ConfirmBankAccountVerificationAction::CSRF_TOKEN_PREFIX, $id),
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** Active profile of the channel; null when it is missing or unusable. */
    private function profile(string $channelCode): ?ApiProfile
    {
        try {
            return $this->profiles->getProfile($channelCode, $this->profiles->getActiveEnvironment($channelCode));
        } catch (PolkurierApiException) {
            return null;
        }
    }

    /** @param BankAccountVerificationPresenter::REFUSED_* $reason */
    private function leave(Request $request, VerificationSubject $subject, string $reason): Response
    {
        $this->flows->clear($request, $subject);
        $this->navigator->flash($request, $this->presenter->refusal($reason, $subject->kind()));

        return $this->navigator->toOrigin($subject->id());
    }
}
