<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubject;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubjectKind;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRouteAccessListener;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * VerificationSubjectResolver for the verification started from a local bank account (ADR-0022 D2), e.g. from the
 * "Verify" button of the account list.
 *
 * Loads the account by id (404 when missing or without a channel), checks the administrator role and, for a POST, a
 * CSRF token bound to `<prefix>account_<id>` (so a shipment token of the same id never opens an account). The payout
 * account is the saved number and name, read again on every call. The page header is the account name with the masked
 * number; the full number never leaves this class except inside PayoutAccount.
 *
 * @internal
 */
final class BankAccountVerificationSubjects implements VerificationSubjectResolver
{
    /** Put between the action's token prefix and the account id, so a shipment token of the same id never matches. */
    public const CSRF_ID_INFIX = 'account_';

    /**
     * @param RepositoryInterface<BankAccountInterface> $accounts
     */
    public function __construct(
        private readonly RepositoryInterface $accounts,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    public function kind(): VerificationSubjectKind
    {
        return VerificationSubjectKind::BankAccount;
    }

    public function csrfTokenId(string $prefix, int $id): string
    {
        return $prefix . self::CSRF_ID_INFIX . $id;
    }

    public function forPost(Request $request, int $id, string $csrfPrefix): ResolvedVerificationSubject
    {
        $this->assertAdministrator();
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken($this->csrfTokenId($csrfPrefix, $id), (string) $request->request->get('_csrf_token')))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        return $this->resolve($id);
    }

    public function forRead(int $id): ResolvedVerificationSubject
    {
        $this->assertAdministrator();

        return $this->resolve($id);
    }

    public function payoutAccount(ResolvedVerificationSubject $resolved): ?PayoutAccount
    {
        \assert($resolved->source instanceof BankAccountInterface);
        $number = $resolved->source->getNumber();
        $name = $resolved->source->getName();
        if (null === $number || '' === $number || null === $name || '' === trim($name)) {
            return null;
        }

        return new PayoutAccount($number, $name);
    }

    public function header(ResolvedVerificationSubject $resolved): array
    {
        \assert($resolved->source instanceof BankAccountInterface);

        return [
            'label' => sprintf('%s (%s)', $resolved->source->getName(), BankAccountMask::mask((string) $resolved->source->getNumber())),
            'url' => null,
        ];
    }

    private function resolve(int $id): ResolvedVerificationSubject
    {
        $account = $this->accounts->find($id);
        $channelCode = $account instanceof BankAccountInterface ? $account->getChannel()?->getCode() : null;
        if (!$account instanceof BankAccountInterface || null === $channelCode) {
            throw new NotFoundHttpException();
        }

        return new ResolvedVerificationSubject(VerificationSubject::bankAccount($id), $channelCode, null, $account);
    }

    private function assertAdministrator(): void
    {
        if (!$this->authorizationChecker->isGranted(AdminRouteAccessListener::REQUIRED_ROLE)) {
            throw new AccessDeniedHttpException();
        }
    }
}
