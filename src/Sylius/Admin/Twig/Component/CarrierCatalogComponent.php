<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Application\Carrier\ChannelCarrierCatalogs;
use Polkurier\SyliusPlugin\Application\Carrier\RefreshCarrierCatalog;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelSettingsRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChannelProfileActionGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RefreshCarrierCatalogAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ProfileActionResultPresenter;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Sylius\TwigHooks\LiveComponent\HookableLiveComponentTrait;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Polkurier services" card of the channel's Polkurier settings as a live component (ADR-0010,
 * decision 3): fetching a service list updates the snapshot summary in place.
 *
 * Renders the stored snapshots only. The carrier list is fetched only by the refresh() action, after
 * the same administrator and CSRF checks as the POST fallback (RefreshCarrierCatalogAction), which
 * the buttons keep using without JavaScript. After a refresh the per-request snapshot memo is reset,
 * so the summary rendered in the same request shows the new list. The session lock is released
 * (LiveSessionRelease) after those checks and before the API call, so other admin requests do not wait for it.
 *
 * @internal
 */
#[AsLiveComponent]
final class CarrierCatalogComponent
{
    use DefaultActionTrait;
    use HookableLiveComponentTrait;

    #[LiveProp]
    public ?int $settingsId = null;

    /** Outcome of the action run in this request; not a prop, so it is gone after the next render. */
    public ?ActionResult $result = null;

    private ?ChannelSettingsInterface $settings = null;

    /**
     * @param ChannelSettingsRepositoryInterface<ChannelSettingsInterface> $repository
     */
    public function __construct(
        private readonly ChannelProfileActionGuard $guard,
        private readonly RefreshCarrierCatalog $refreshCarrierCatalog,
        private readonly ChannelCarrierCatalogs $catalogs,
        private readonly ProfileActionResultPresenter $presenter,
        private readonly ChannelSettingsRepositoryInterface $repository,
        private readonly LiveSessionRelease $session,
    ) {
    }

    /** Settings of the card (channel for the summary and the mapping link); one query per request. */
    public function getSettings(): ?ChannelSettingsInterface
    {
        return $this->settings ??= null === $this->settingsId ? null : $this->repository->find($this->settingsId);
    }

    /**
     * Fetches and stores the service list of the saved profile of the given environment.
     *
     * @param string $environment "sandbox" or "production"
     * @param string $token       CSRF token issued for this settings id
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException     for unknown settings or environment
     */
    #[LiveAction]
    public function refresh(#[LiveArg] string $environment, #[LiveArg] string $token): void
    {
        [$channelCode, $apiEnvironment] = $this->guard->resolveWithToken((int) $this->settingsId, $environment, $token, RefreshCarrierCatalogAction::CSRF_TOKEN_PREFIX);
        $this->session->release();

        $this->result = $this->presenter->carrierCatalog(($this->refreshCarrierCatalog)($channelCode, $apiEnvironment));
        $this->catalogs->reset();
    }
}
