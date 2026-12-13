<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelSettingsRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRouteAccessListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Shared entry check of the admin actions that work on one saved profile of a channel (test
 * connection, refresh carrier list), both as POST controllers and as live component actions.
 *
 * Checks, in this order and before anything else runs: administrator access, a CSRF token bound
 * to the action and the settings id, then resolves the settings to the channel code and the
 * requested environment. Submitted form data is never read; the actions use the saved profile.
 *
 * @internal
 */
final class ChannelProfileActionGuard
{
    /**
     * @param ChannelSettingsRepositoryInterface<ChannelSettingsInterface> $repository
     */
    public function __construct(
        private readonly ChannelSettingsRepositoryInterface $repository,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    /**
     * @param string $csrfTokenPrefix action-specific prefix; the token id is the prefix followed by the settings id
     *
     * @return array{string, ApiEnvironment} channel code and environment of the saved profile
     *
     * @throws AccessDeniedHttpException when the user is not an administrator or the CSRF token is invalid
     * @throws NotFoundHttpException     when the settings or the environment do not exist
     */
    public function resolve(Request $request, int $settingsId, string $environment, string $csrfTokenPrefix): array
    {
        return $this->resolveWithToken($settingsId, $environment, (string) $request->request->get('_csrf_token'), $csrfTokenPrefix);
    }

    /**
     * Same checks for a live component action, which receives the CSRF token as an action argument
     * (live requests carry no token of their own; ADR-0010, decision 3).
     *
     * @param string $csrfToken       submitted token value
     * @param string $csrfTokenPrefix action-specific prefix; the token id is the prefix followed by the settings id
     *
     * @return array{string, ApiEnvironment} channel code and environment of the saved profile
     *
     * @throws AccessDeniedHttpException when the user is not an administrator or the CSRF token is invalid
     * @throws NotFoundHttpException     when the settings or the environment do not exist
     */
    public function resolveWithToken(int $settingsId, string $environment, string $csrfToken, string $csrfTokenPrefix): array
    {
        if (!$this->authorizationChecker->isGranted(AdminRouteAccessListener::REQUIRED_ROLE)) {
            throw new AccessDeniedHttpException();
        }

        $token = new CsrfToken($csrfTokenPrefix . $settingsId, $csrfToken);
        if (!$this->csrfTokenManager->isTokenValid($token)) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $channelCode = $this->repository->find($settingsId)?->getChannel()?->getCode();
        $apiEnvironment = ApiEnvironment::tryFrom($environment);
        if (null === $channelCode || null === $apiEnvironment) {
            throw new NotFoundHttpException();
        }

        return [$channelCode, $apiEnvironment];
    }
}
