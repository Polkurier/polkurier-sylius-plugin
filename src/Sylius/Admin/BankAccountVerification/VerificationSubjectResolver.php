<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubjectKind;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Symfony\Component\HttpFoundation\Request;

/**
 * Turns the id in a verification route into the subject the verification runs for (ADR-0022 D2).
 *
 * The five admin actions and the two GET pages are the same for a shipment draft and for a local bank account; this
 * is the one seam where they differ: how the entity is loaded and guarded, which payout account it stands for, how the
 * CSRF token is bound to it and what the page header shows. Implementations: ShipmentVerificationSubjects and
 * BankAccountVerificationSubjects.
 *
 * @internal
 */
interface VerificationSubjectResolver
{
    /** Which kind of subject this resolver serves. */
    public function kind(): VerificationSubjectKind;

    /**
     * Id of the CSRF token of an action for one subject; a token of another kind or another subject never matches.
     *
     * @param string $prefix action token prefix (`CSRF_TOKEN_PREFIX` of the action)
     * @param int    $id     id of the subject
     */
    public function csrfTokenId(string $prefix, int $id): string;

    /**
     * The subject for a state-changing request: administrator, CSRF token, existence, and for a shipment that it was
     * not submitted.
     *
     * @param string $csrfPrefix `CSRF_TOKEN_PREFIX` of the action
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException when the user is no administrator or the token is invalid
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException     when the subject does not exist
     * @throws \Symfony\Component\HttpKernel\Exception\ConflictHttpException     when a shipment was already submitted
     */
    public function forPost(Request $request, int $id, string $csrfPrefix): ResolvedVerificationSubject;

    /**
     * The subject for a read-only page: administrator and existence only.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException when the user is no administrator
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException     when the subject does not exist
     */
    public function forRead(int $id): ResolvedVerificationSubject;

    /**
     * The account to verify, read again from the local state on every call, never from a form or the session.
     *
     * @return PayoutAccount|null null when the subject has no account with a number and a label
     */
    public function payoutAccount(ResolvedVerificationSubject $resolved): ?PayoutAccount;

    /**
     * What the page header shows about the subject: the label, and a link when it has a page of its own. Never a
     * full account number.
     *
     * @return array{label: string, url: string|null}
     */
    public function header(ResolvedVerificationSubject $resolved): array;
}
