<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Admin action "save waybill in Sylius" on a submitted shipment (R6 S4, ADR-0013, decision F5).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it
 * must see a submitted shipment, because only a created order has a waybill. Reads nothing from the form
 * besides the token: the waybill comes from the stored record. The editability rules of the draft do not
 * apply (F6). Runs SyncShipmentTracking once, flashes its outcome and redirects to the draft page
 * (post/redirect/get).
 *
 * @internal
 */
final class SyncShipmentTrackingAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_shipment_tracking_sync_';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly SyncShipmentTracking $sync,
        private readonly TrackingSyncPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);

        $result = $this->presenter->present(($this->sync)($id));

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
