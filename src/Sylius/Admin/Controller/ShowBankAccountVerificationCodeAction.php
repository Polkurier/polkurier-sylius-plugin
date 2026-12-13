<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationPageRenderer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

/**
 * Admin page "enter the verification code" of the payout account verification (ADR-0021 W3).
 *
 * GET only, administrators only, never calls the Polkurier API: the code field (and the PIN field when the account
 * needs it) posting to ConfirmBankAccountVerificationAction, the static expiry time of the code, and the "send again"
 * or "send a new code" buttons posting to SendBankAccountVerificationCodeAction. Without an accepted statement the
 * admin goes to the statement page, without a live flow to the draft (VerificationPageRenderer).
 *
 * @internal
 */
final class ShowBankAccountVerificationCodeAction
{
    public function __construct(private readonly VerificationPageRenderer $pages)
    {
    }

    public function __invoke(Request $request, int $id): Response
    {
        if (!$request->isMethod('GET')) {
            throw new MethodNotAllowedHttpException(['GET']);
        }

        return $this->pages->render($request, $id, VerificationPageRenderer::CODE);
    }
}
