<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Connection\TestConnection;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ProfileActionResultPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Admin action "test connection" for one saved profile (ADR-0007, decision 8).
 *
 * POST only, with a CSRF token bound to the settings id, and only for administrators (checked by
 * ChannelProfileActionGuard). Runs the read-only TestConnection use case and redirects back to the
 * edit page (post/redirect/get) with a flash message: the outcome, the correlation id on failure and
 * a clear note when the mock transport only simulated the answer. Submitted form data is never
 * used; the saved profile is.
 *
 * The session lock is released (LiveSessionRelease) after the guard and before the API call; the flash message
 * added afterwards reopens the session.
 *
 * @internal
 */
final class TestConnectionAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::TEST_CONNECTION_PREFIX;

    public function __construct(
        private readonly ChannelProfileActionGuard $guard,
        private readonly TestConnection $testConnection,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ProfileActionResultPresenter $presenter,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    public function __invoke(Request $request, int $id, string $environment): RedirectResponse
    {
        [$channelCode, $apiEnvironment] = $this->guard->resolve($request, $id, $environment, self::CSRF_TOKEN_PREFIX);
        $this->sessionRelease->release();

        $result = $this->presenter->connectionTest(($this->testConnection)($channelCode, $apiEnvironment));

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_channel_settings_update', ['id' => $id]));
    }
}
