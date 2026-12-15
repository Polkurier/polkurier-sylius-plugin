<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * Admin action "save waybill in Sylius" on a submitted shipment (R6 S4, ADR-0013, decision F5).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it
 * must see a submitted shipment, because only a created order has a waybill. Reads only the optional
 * external_order_id besides the token (ADR-0024: the order a page shows; absent means the shipment's slot): the
 * waybill comes from the stored record. The editability rules of the draft do not
 * apply (F6). Runs SyncShipmentTracking once, flashes its outcome and redirects to the page of the order
 * (ShipmentOrderPage, post/redirect/get).
 *
 * @internal
 */
final class SyncShipmentTrackingAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_TRACKING_SYNC_PREFIX;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly SyncShipmentTracking $sync,
        private readonly TrackingSyncPresenter $presenter,
        private readonly ShipmentOrderPage $orderPage,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);

        // ADR-0024: the order page posts its external_order_id; without one the shipment's slot is meant, as before.
        $externalOrderId = (string) $request->request->get('external_order_id');
        $result = $this->presenter->present(($this->sync)($id, '' === $externalOrderId ? null : $externalOrderId));

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return $this->orderPage->redirect($id, $externalOrderId);
    }
}
