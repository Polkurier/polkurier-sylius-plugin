<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Application\Draft\InvalidDraftEditException;
use Polkurier\SyliusPlugin\Application\Draft\OpenRecipientPointMap;
use Polkurier\SyliusPlugin\Application\Draft\OverrideRecipientPoint;
use Polkurier\SyliusPlugin\Application\Draft\RecipientPointChangeOutcome;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\PickupPoint\PointsMapOutcome;
use Polkurier\SyliusPlugin\Application\Port\SimulatedPickupPointCatalog;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\RecipientPointChangePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\PickupPoint\PointsMapAssets;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Pickup point" card of an editable shipment draft as a live component (ADR-0014 W7c, ADR-0010 decision 3).
 *
 * Sylius admin adapter over OverrideRecipientPoint: the `change` action confirms the typed point with the API and,
 * when it is saved, reloads the page with a flash message (the point changes the whole draft: status, quote,
 * comparison); every other outcome is shown in this card and nothing is saved, so the admin can correct the id
 * without losing the rest of the page. A draft saved by someone else in the meantime also reloads the page, with the
 * conflict message. The action checks the administrator role and the same CSRF token as the POST fallback
 * (ChangeRecipientPointAction) before the shipment is loaded, and releases the session before the API call.
 * "Restore the customer's point" stays a plain POST. Props are the shipment id, the draft version the page showed
 * and the typed point id (a public carrier point code): no address, login or other draft data reaches the browser.
 *
 * Points map (ADR-0012): with `admin_points_map.enabled` the card also offers the Polkurier points map widget. The
 * `openMap` action, after the same checks as `change`, asks OpenRecipientPointMap for the account's map token and hands
 * it to the plugin's static script (`public/checkout-pickup-point.js`, the same as in the checkout) in the browser event
 * PointsMapAssets::MAP_EVENT, so the token reaches the admin only in the response of that POST, never in the page HTML
 * or the props. The point confirmed on the map comes back through the `choose` action, which runs `change` with it, so
 * the API confirms the point before it is stored. With the `mock` transport the card lists the simulated points instead.
 *
 * @internal
 */
#[AsLiveComponent]
final class ShipmentDraftRecipientPointComponent
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    /** Key of the card's map elements and of the browser event's `methodCode` (the script keys blocks by it). */
    public const MAP_KEY = 'draft';

    /** Id of the page's empty change form, posted by the save button without JavaScript. */
    public const POINT_FORM_ID = 'polkurier-recipient-point-form';

    /** Id of the page's empty restore form, posted by the restore button with or without JavaScript. */
    public const RESTORE_FORM_ID = 'polkurier-recipient-point-restore-form';

    #[LiveProp]
    public ?int $shipmentId = null;

    /** Version of the stored draft the page showed (null: nothing stored yet); a newer one is a conflict. */
    #[LiveProp]
    public ?int $version = null;

    /** Point id typed by the admin; untrusted, checked by the action before anything is asked. */
    #[LiveProp(writable: true)]
    public string $pointId = '';

    /** The draft shown; passed by the page on the first render, rebuilt from the shipment id in a live request. */
    public ?ShipmentDraft $draft = null;

    /** Whether the draft can still be edited; false once the shipment was submitted or locked in the meantime. */
    public bool $editable = true;

    /** Outcome of a change that did not save the point; not a prop, so it is gone after the next render. */
    public ?ActionResult $result = null;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly OverrideRecipientPoint $override,
        private readonly RecipientPointChangePresenter $presenter,
        private readonly LiveSessionRelease $session,
        private readonly RequestStack $requestStack,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly OpenRecipientPointMap $maps,
        private readonly PointsMapAssets $mapAssets,
        private readonly ?SimulatedPickupPointCatalog $simulatedPoints,
        private readonly bool $mapEnabled,
    ) {
    }

    /**
     * The "Check and save" button: like ChangeRecipientPointAction for a typed point id. Returns a redirect to the
     * draft page (with a flash message) when the point was saved or the draft changed in the meantime; otherwise the
     * message is shown in the card. A shipment submitted or locked since the page was shown locks the card without
     * an API call.
     *
     * @param string $token CSRF token issued for this shipment (CsrfTokenIds::RECIPIENT_POINT_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the shipment or its channel is unknown
     */
    #[LiveAction]
    public function change(#[LiveArg] string $token): ?RedirectResponse
    {
        try {
            $shipment = $this->access->shipmentForToken((int) $this->shipmentId, $token, CsrfTokenIds::RECIPIENT_POINT_PREFIX);
        } catch (ConflictHttpException) {
            $this->lock();

            return null;
        }
        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            $this->lock();

            return null;
        }
        $channelCode = $this->access->channelCodeOf($shipment);

        $draft = $this->drafts->forShipment($shipment);
        $this->draft = $draft;
        $pointId = trim($this->pointId);
        if (!PickupPoint::isValidId($pointId)) {
            $this->result = $this->presenter->invalid();

            return null;
        }

        $this->session->release();

        try {
            $change = $this->override->change($draft, $channelCode, $pointId, $this->version);
        } catch (DraftConflictException) {
            $this->drafts->reset();

            return $this->reload($this->presenter->conflict());
        } catch (InvalidDraftEditException) {
            $this->result = $this->presenter->invalid();

            return null;
        }
        $this->drafts->reset();

        if (RecipientPointChangeOutcome::Saved === $change->outcome) {
            return $this->reload($this->presenter->present($change));
        }
        $this->result = $this->presenter->present($change);

        return null;
    }

    /**
     * The "Choose on the map" button: on success the browser receives PointsMapAssets::MAP_EVENT with the map token,
     * the provider of the draft's service, the recipient's country and the widget files of the token's environment;
     * any other outcome is shown in the card. Nothing is saved here. Refused in the card without an API call when the
     * map is switched off; a shipment submitted or locked since the page was shown locks the card.
     *
     * @param string $token CSRF token issued for this shipment (CsrfTokenIds::RECIPIENT_POINT_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the shipment or its channel is unknown
     */
    #[LiveAction]
    public function openMap(#[LiveArg] string $token): void
    {
        try {
            $shipment = $this->access->shipmentForToken((int) $this->shipmentId, $token, CsrfTokenIds::RECIPIENT_POINT_PREFIX);
        } catch (ConflictHttpException) {
            $this->lock();

            return;
        }
        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            $this->lock();

            return;
        }
        $channelCode = $this->access->channelCodeOf($shipment);
        $draft = $this->drafts->forShipment($shipment);
        $this->draft = $draft;
        if (!$this->mapEnabled) {
            $this->result = $this->presenter->mapUnavailable();

            return;
        }

        $this->session->release();

        $opening = $this->maps->open($draft, $channelCode);
        if (PointsMapOutcome::Ready !== $opening->outcome || null === $opening->token || null === $opening->environment) {
            $this->result = $this->presenter->mapOpening($opening);

            return;
        }

        $this->dispatchBrowserEvent(PointsMapAssets::MAP_EVENT, [
            'methodCode' => self::MAP_KEY,
            'token' => $opening->token->getToken(),
            'provider' => $opening->provider,
            'country' => $opening->countryCode,
            ...$this->mapAssets->forEnvironment($opening->environment),
        ]);
    }

    /**
     * A point confirmed on the map or picked from the simulated list: saved exactly like a typed id (see change()),
     * so the API confirms it and the draft's rules apply.
     *
     * @param string $pointId point id from the map widget or the simulated list (untrusted)
     * @param string $token   CSRF token issued for this shipment (CsrfTokenIds::RECIPIENT_POINT_PREFIX)
     *
     * @return RedirectResponse|null see change()
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the shipment or its channel is unknown
     */
    #[LiveAction]
    public function choose(#[LiveArg] string $pointId, #[LiveArg] string $token): ?RedirectResponse
    {
        $this->pointId = $pointId;

        return $this->change($token);
    }

    /**
     * Whether the card offers the points map or the simulated list: switched on, and the draft's service has a known
     * map provider. Reads no API.
     */
    public function isMapOffered(): bool
    {
        return $this->mapEnabled && null !== $this->draft && null !== $this->maps->providerFor($this->draft);
    }

    /**
     * Fictitious points offered instead of the map with the `mock` transport, for the draft's service.
     *
     * @return list<PickupPoint> empty with the `http` transport, when the map is not offered or the provider has none
     */
    public function simulatedPoints(): array
    {
        $provider = null === $this->draft ? null : $this->maps->providerFor($this->draft);

        return !$this->mapEnabled || null === $provider || null === $this->simulatedPoints ? [] : $this->simulatedPoints->simulatedPoints($provider);
    }

    /**
     * Rebuilds the draft for a live re-render; reads the database only.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator
     * @throws NotFoundHttpException                                              when the shipment is unknown
     */
    #[PreReRender]
    public function loadForReRender(): void
    {
        if (null !== $this->draft) {
            return;
        }

        $shipment = $this->access->shipment((int) $this->shipmentId);
        $this->editable = $this->editable && ShipmentDraftPageRenderer::isEditable($shipment) && !$this->access->isSubmitted((int) $this->shipmentId);
        $this->draft = $this->drafts->forShipment($shipment);
    }

    /** CSRF token id of the change action (the same as of the POST fallback), for the template. */
    public function tokenId(): string
    {
        return CsrfTokenIds::RECIPIENT_POINT_PREFIX . (int) $this->shipmentId;
    }

    private function lock(): void
    {
        $this->editable = false;
        $this->result = $this->presenter->notEditable();
    }

    private function reload(ActionResult $result): RedirectResponse
    {
        $session = $this->requestStack->getCurrentRequest()?->hasSession() ? $this->requestStack->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => (int) $this->shipmentId]));
    }
}
