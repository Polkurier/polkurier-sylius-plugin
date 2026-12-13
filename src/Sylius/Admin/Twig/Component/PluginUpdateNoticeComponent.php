<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Application\UpdateCheck\CheckPluginUpdate;
use Polkurier\SyliusPlugin\Application\UpdateCheck\PluginUpdateStatus;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRouteAccessListener;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Notice "a newer release of the Polkurier plugin is available" on the shipment draft and integration health pages
 * (ADR-0023, ADR-0010 decision 3).
 *
 * Sylius admin adapter over CheckPluginUpdate: the first render reads the remembered status only (CheckPluginUpdate::
 * status(), no network), so the page GET never waits for the release source. When a read is due, the root asks once
 * by itself, through the `check` action fired by the `live:connect` event (the same one-shot mechanism as the pickup
 * card, ShipmentDraftPickupComponent::load). The action checks the administrator role and its own CSRF token, releases
 * the admin session and only then calls CheckPluginUpdate::refresh(), which repeats every throttling condition on the
 * server, so a replayed or forged trigger costs nothing. Only the one-time trigger is a prop; nothing about the shop
 * reaches the browser state.
 *
 * @internal
 */
#[AsLiveComponent]
final class PluginUpdateNoticeComponent
{
    use DefaultActionTrait;

    /** CSRF token id of the `check` action; one token per admin session, the action has no subject. */
    public const CSRF_TOKEN_ID = 'polkurier_plugin_update_check';

    /** Set once the action ran, so a later re-render never announces the automatic check again. */
    #[LiveProp]
    public bool $checked = false;

    /** Status shown; read lazily from memory, replaced by the result of the action. Not a prop. */
    private ?PluginUpdateStatus $status = null;

    public function __construct(
        private readonly CheckPluginUpdate $checkPluginUpdate,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly LiveSessionRelease $session,
    ) {
    }

    /**
     * The update status for the template: the remembered one on a render, the refreshed one after the action.
     *
     * @return PluginUpdateStatus never null; reading it never calls the release source
     */
    public function status(): PluginUpdateStatus
    {
        return $this->status ??= $this->checkPluginUpdate->status();
    }

    /**
     * Whether the root fires the `check` action after the live controller connects: a read is due and none was
     * triggered by this component yet.
     */
    public function autoCheck(): bool
    {
        return !$this->checked && $this->status()->needsRefresh;
    }

    /**
     * Reads the published releases when CheckPluginUpdate considers a read due, and shows the resulting status.
     *
     * @param string $token CSRF token issued for CSRF_TOKEN_ID
     *
     * @throws AccessDeniedHttpException for a non-administrator or an invalid token
     */
    #[LiveAction]
    public function check(#[LiveArg] string $token): void
    {
        $this->checked = true;
        if (!$this->authorizationChecker->isGranted(AdminRouteAccessListener::REQUIRED_ROLE)) {
            throw new AccessDeniedHttpException();
        }
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $this->session->release();
        $this->status = $this->checkPluginUpdate->refresh();
    }
}
