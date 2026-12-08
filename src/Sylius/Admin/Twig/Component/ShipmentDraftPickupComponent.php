<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Pickup\AvailablePickupWindows;
use Polkurier\SyliusPlugin\Application\Pickup\FetchPickupWindows;
use Polkurier\SyliusPlugin\Application\Pickup\PickupWindowsOutcome;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupWindowsResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\FetchPickupWindowsAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\PickupWindowsPresenter;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Courier pickup" card of an editable shipment draft as a live component (ADR-0014 W7a, ADR-0010 decision 3).
 *
 * Sylius admin adapter: the first render gets the draft and the cached windows from the draft page (so the page
 * GET still calls no API); when no windows are cached and the AvailablePickupWindows rules allow it, the card asks
 * once by itself, through the `load` action fired by the `live:connect` event. The "Fetch pickup windows" button
 * runs the `fetch` action. Both actions check the administrator role and the same CSRF token as the POST fallback
 * (FetchPickupWindowsAction) before the shipment is loaded, and call the API only through FetchPickupWindows.
 * Without JavaScript the card's buttons post the helper forms of the page, as before. Only the shipment id and the
 * one-time trigger are props: no draft data, login or postcode reaches the browser state.
 *
 * @internal
 */
#[AsLiveComponent]
final class ShipmentDraftPickupComponent
{
    use DefaultActionTrait;

    #[LiveProp]
    public ?int $shipmentId = null;

    /** One-time trigger of the automatic fetch; every action turns it off, so a re-render never fetches again. */
    #[LiveProp]
    public bool $autoFetch = false;

    /** The draft shown; passed by the page on the first render, rebuilt from the shipment id in a live request. */
    public ?ShipmentDraft $draft = null;

    /** Cached windows for the draft's query; passed by the page on the first render. */
    public ?PickupWindowsResult $windows = null;

    /** Whether the draft can still be edited; false once the shipment was submitted in the meantime. */
    public bool $editable = true;

    /** Outcome of the action run in this request; not a prop, so it is gone after the next render. */
    public ?ActionResult $result = null;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly AvailablePickupWindows $available,
        private readonly FetchPickupWindows $fetch,
        private readonly PickupWindowsPresenter $presenter,
        private readonly LiveSessionRelease $session,
    ) {
    }

    /**
     * Fetches the windows once when the card connects without cached windows (PK-D1). Silent on success (PK-D7);
     * a failure shows the presenter's message with its correlation id. The server checks the rules again, so a
     * replayed or late request calls the API only when the windows are still missing and the fetch is allowed.
     *
     * @param string $token CSRF token issued for this shipment (FetchPickupWindowsAction::CSRF_TOKEN_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the shipment or its channel is unknown
     */
    #[LiveAction]
    public function load(#[LiveArg] string $token): void
    {
        $this->autoFetch = false;

        try {
            $shipment = $this->access->shipmentForToken((int) $this->shipmentId, $token, FetchPickupWindowsAction::CSRF_TOKEN_PREFIX);
        } catch (ConflictHttpException) {
            // Submitted since the page was shown: nothing to fetch, the card renders as locked.
            $this->editable = false;

            return;
        }
        $channelCode = self::channelCode($shipment);
        $draft = $this->drafts->forShipment($shipment);
        $this->draft = $draft;

        $availability = $this->available->availabilityFor($draft, $channelCode);
        $this->windows = $availability->windows;
        if (!$availability->autoFetch) {
            return;
        }

        $this->session->release();
        $report = ($this->fetch)($draft, $channelCode, false, true);
        $this->windows = $report->windows ?? $this->windows;
        if (PickupWindowsOutcome::Fetched !== $report->outcome && PickupWindowsOutcome::Cached !== $report->outcome) {
            $this->result = $this->presenter->present($report, $draft->pickupRules);
        }
    }

    /**
     * The "Fetch pickup windows" button: like FetchPickupWindowsAction, with the outcome shown in the card.
     *
     * @param string $token CSRF token issued for this shipment (FetchPickupWindowsAction::CSRF_TOKEN_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the shipment or its channel is unknown
     * @throws ConflictHttpException                                              when the shipment was already submitted
     */
    #[LiveAction]
    public function fetch(#[LiveArg] string $token): void
    {
        $this->run($token, false);
    }

    /**
     * The "Fetch pickup windows again" button: asks the API past the cache, so a window the courier closed since can
     * disappear; a failed refresh keeps the cached windows.
     *
     * @param string $token CSRF token issued for this shipment (FetchPickupWindowsAction::CSRF_TOKEN_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the shipment or its channel is unknown
     * @throws ConflictHttpException                                              when the shipment was already submitted
     */
    #[LiveAction]
    public function refresh(#[LiveArg] string $token): void
    {
        $this->run($token, true);
    }

    /**
     * Rebuilds the draft for a live re-render that ran no action; reads the database and the cache only.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator
     * @throws NotFoundHttpException                                              when the shipment is unknown
     */
    #[PreReRender]
    public function loadForReRender(): void
    {
        if (null !== $this->draft || !$this->editable) {
            return;
        }

        $shipment = $this->access->shipment((int) $this->shipmentId);
        $this->editable = ShipmentDraftPageRenderer::isEditable($shipment) && !$this->access->isSubmitted((int) $this->shipmentId);
        $this->draft = $this->drafts->forShipment($shipment);
        $this->windows = $this->available->forDraft($this->draft, self::channelCode($shipment));
    }

    private function run(string $token, bool $refresh): void
    {
        $this->autoFetch = false;
        $shipment = $this->access->shipmentForToken((int) $this->shipmentId, $token, FetchPickupWindowsAction::CSRF_TOKEN_PREFIX);
        $channelCode = self::channelCode($shipment);
        $draft = $this->drafts->forShipment($shipment);
        $this->draft = $draft;

        $this->session->release();
        $report = ($this->fetch)($draft, $channelCode, $refresh);
        $this->result = $this->presenter->present($report, $draft->pickupRules);
        $this->windows = $report->windows ?? $this->available->forDraft($draft, $channelCode);
    }

    /** CSRF token id of the fetch actions, for the template. */
    public function tokenId(): string
    {
        return FetchPickupWindowsAction::CSRF_TOKEN_PREFIX . (int) $this->shipmentId;
    }

    private static function channelCode(ShipmentInterface $shipment): string
    {
        $channelCode = $shipment->getOrder()?->getChannel()?->getCode();
        if (null === $channelCode) {
            throw new NotFoundHttpException();
        }

        return $channelCode;
    }
}
