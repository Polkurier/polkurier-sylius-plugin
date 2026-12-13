<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationPageRenderer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

/**
 * Admin page "account holder statement" of the payout account verification (ADR-0021 W3).
 *
 * GET only, administrators only, never calls the Polkurier API: shows the statement kept in the session flow, the
 * masked payout account and the environment and host it is about, with the checkbox that POSTs to
 * SendBankAccountVerificationCodeAction. Without a live flow the admin returns to the draft (VerificationPageRenderer).
 *
 * @internal
 */
final class ShowBankAccountStatementAction
{
    public function __construct(private readonly VerificationPageRenderer $pages)
    {
    }

    public function __invoke(Request $request, int $id): Response
    {
        if (!$request->isMethod('GET')) {
            throw new MethodNotAllowedHttpException(['GET']);
        }

        return $this->pages->render($request, $id, VerificationPageRenderer::STATEMENT);
    }
}
