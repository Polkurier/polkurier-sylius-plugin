<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Admin page of one detached Polkurier order of a shipment (ADR-0024 S3): an earlier order that stays live after the
 * admin started an additional parcel.
 *
 * GET only, administrators only (ShipmentDraftAccess). The order is read by the pair (shipment, external_order_id)
 * (ShipmentSubmissionStore::lookupOrder()), so an order of another shipment is never shown; the route accepts only the
 * UUID shape of SubmissionIdentity::ORDER_ID_PATTERN. The page is the same as the slot order's
 * (ShipmentDraftPageRenderer::renderOrder()): label, status, tracking and cancellation work on this order, there is no
 * reconcile, release or "additional parcel" action. An order that is the shipment's slot, cancelled or unknown sends
 * the admin to the draft page, which shows the shipment as it is. Never calls the Polkurier API; the response is
 * private and no-store.
 *
 * @internal
 */
final class ShowShipmentOrderAction
{
    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ShipmentDraftPageRenderer $renderer,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param int    $id    Sylius shipment id
     * @param string $order external_order_id of the order (UUID, checked by the route)
     *
     * @return Response the order page, or a redirect to the shipment's draft page
     */
    public function __invoke(int $id, string $order): Response
    {
        $shipment = $this->access->shipment($id);

        $record = $this->submissions->lookupOrder($id, $order);
        if (null === $record || !$record->detached) {
            return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
        }

        return $this->renderer->renderOrder($shipment, $record);
    }
}
