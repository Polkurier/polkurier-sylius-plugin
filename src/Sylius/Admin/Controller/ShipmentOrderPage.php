<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionIdentity;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where the admin lands after an action on one Polkurier order of a shipment (ADR-0024 S3).
 *
 * Shared by the POST actions that work on a posted external_order_id (label, status refresh, tracking sync, cancel,
 * cancel check and resolve, remote-cancellation acknowledgement) and by the confirmation pages that send the admin
 * back. A shipment's slot order lives on the draft page URL (R6); a detached order, live after an additional parcel
 * was started, has its own page (ShowShipmentOrderAction). The decision is made after the action from the stored state
 * (ShipmentSubmissionStore::lookupOrder(), one indexed read): an order that is detached and still live goes to its
 * page, anything else (the slot, a cancelled or unknown order, a malformed id) to the draft page, which shows the
 * shipment as it now is. The posted id is only compared, never echoed.
 *
 * @internal
 */
final class ShipmentOrderPage
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ShipmentSubmissionStore $submissions,
    ) {
    }

    /**
     * URL of the page that shows the order now.
     *
     * @param int    $shipmentId      Sylius shipment id
     * @param string $externalOrderId external_order_id the admin acted on (untrusted form input)
     *
     * @return string the detached order's page while it is live and detached, otherwise the shipment's draft page
     */
    public function url(int $shipmentId, string $externalOrderId): string
    {
        if (1 === preg_match(SubmissionIdentity::ORDER_ID_PATTERN, $externalOrderId) &&
            true === $this->submissions->lookupOrder($shipmentId, $externalOrderId)?->detached) {
            return $this->urlGenerator->generate('polkurier_sylius_admin_shipment_order_show', ['id' => $shipmentId, 'order' => $externalOrderId]);
        }

        return $this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $shipmentId]);
    }

    /**
     * Redirect to url() (post/redirect/get).
     *
     * @param int    $shipmentId      Sylius shipment id
     * @param string $externalOrderId external_order_id the admin acted on (untrusted form input)
     * @param int    $status          302 by default; 303 for the label download, as before
     */
    public function redirect(int $shipmentId, string $externalOrderId, int $status = Response::HTTP_FOUND): RedirectResponse
    {
        return new RedirectResponse($this->url($shipmentId, $externalOrderId), $status);
    }
}
