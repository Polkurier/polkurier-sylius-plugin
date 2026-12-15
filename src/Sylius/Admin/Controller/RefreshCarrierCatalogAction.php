<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Carrier\RefreshCarrierCatalog;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ProfileActionResultPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Admin action "refresh the Polkurier service list" for one saved profile (ADR-0008, decision 7).
 *
 * The only entry point that fetches the carrier list: GET pages read the stored snapshot only. POST
 * with a CSRF token bound to the settings id, administrators only (ChannelProfileActionGuard), for
 * either environment, active or not. Runs RefreshCarrierCatalog and redirects back to the edit page
 * (post/redirect/get) with a flash message: the number of services, a warning when an empty answer
 * was ignored or entries were dropped, a note for simulated lists and the correlation id on failure.
 *
 * The session lock is released (LiveSessionRelease) after the guard and before the API call; the flash message
 * added afterwards reopens the session.
 *
 * @internal
 */
final class RefreshCarrierCatalogAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::REFRESH_CARRIERS_PREFIX;

    public function __construct(
        private readonly ChannelProfileActionGuard $guard,
        private readonly RefreshCarrierCatalog $refreshCarrierCatalog,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ProfileActionResultPresenter $presenter,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    public function __invoke(Request $request, int $id, string $environment): RedirectResponse
    {
        [$channelCode, $apiEnvironment] = $this->guard->resolve($request, $id, $environment, self::CSRF_TOKEN_PREFIX);
        $this->sessionRelease->release();

        $result = $this->presenter->carrierCatalog(($this->refreshCarrierCatalog)($channelCode, $apiEnvironment));

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_channel_settings_update', ['id' => $id]));
    }
}
