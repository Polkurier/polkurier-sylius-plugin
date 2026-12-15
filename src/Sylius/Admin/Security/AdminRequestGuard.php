<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * The one place where the plugin's admin actions check "administrator, then CSRF token" (QUAL-12).
 *
 * Sylius admin layer, below the entry-check classes of the actions (ShipmentDraftAccess, ChannelProfileActionGuard,
 * BulkShipmentsAccess, BankAccountVerificationSubjects) and the few actions and live components that check by
 * themselves. It is the second line of defence behind AdminRouteAccessListener and the admin firewall. Callers keep the
 * order role, then token, then reading the resource, so a forged request never loads anything. Works over the Symfony
 * authorization checker and CSRF token manager; it knows no token ids, those come from CsrfTokenIds.
 *
 * @internal
 */
final class AdminRequestGuard
{
    public function __construct(
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    /**
     * Refuses a user without the administrator role (AdminRouteAccessListener::REQUIRED_ROLE).
     *
     * @throws AccessDeniedHttpException without a message when the role is missing
     */
    public function assertAdministrator(): void
    {
        if (!$this->authorizationChecker->isGranted(AdminRouteAccessListener::REQUIRED_ROLE)) {
            throw new AccessDeniedHttpException();
        }
    }

    /**
     * Refuses a CSRF token that is missing or does not match the given token id. Checks the token only; callers that
     * also need the role call assertAdministrator() first.
     *
     * @param string      $tokenId the full token id, e.g. an action prefix followed by the subject id
     * @param string|null $token   the submitted value; null (no usable value) is refused without asking the token manager
     *
     * @throws AccessDeniedHttpException with the message "Invalid CSRF token." when the token is missing or invalid
     */
    public function assertCsrf(string $tokenId, ?string $token): void
    {
        if (null === $token || !$this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    /**
     * Entry check of a state-changing form POST: the administrator role, then the `_csrf_token` field for the token id.
     * A field that is absent or not a string counts as a missing token.
     *
     * @param string $tokenId the full token id the form was rendered with
     *
     * @throws AccessDeniedHttpException when the role is missing (no message) or the token is invalid ("Invalid CSRF token.")
     */
    public function assertPost(Request $request, string $tokenId): void
    {
        $this->assertAdministrator();

        $token = $request->request->get('_csrf_token');
        $this->assertCsrf($tokenId, \is_string($token) ? $token : null);
    }
}
