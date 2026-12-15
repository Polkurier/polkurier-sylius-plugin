<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationStarter;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationSubjectResolver;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

/**
 * Admin action "verify the payout account": starts the verification of a shipment draft refused with
 * BANK_ACCOUNT_NOT_VERIFIED (ADR-0021 W3) or of a local bank account (ADR-0022 D2).
 *
 * POST only, administrators only, CSRF token bound to the subject id (VerificationSubjectResolver; a shipment token
 * never opens a bank account and the other way round); a shipment already submitted is refused with 409 and one the
 * Sylius states lock gets a flash. The payout account comes from the local state, never from the form. Everything
 * after the guards is VerificationStarter. One class, two service definitions: one per kind of subject.
 *
 * @internal
 */
final class StartBankAccountVerificationAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::BANK_VERIFICATION_START_PREFIX;

    /** @see VerificationStarter::TIME_LIMIT_SECONDS */
    public const TIME_LIMIT_SECONDS = VerificationStarter::TIME_LIMIT_SECONDS;

    public function __construct(
        private readonly VerificationSubjectResolver $resolver,
        private readonly VerificationStarter $starter,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        if (!$request->isMethod('POST')) {
            throw new MethodNotAllowedHttpException(['POST']);
        }
        $resolved = $this->resolver->forPost($request, $id, self::CSRF_TOKEN_PREFIX);

        return $this->starter->start($request, $resolved) ?? throw new \LogicException('A loud start always redirects.');
    }
}
