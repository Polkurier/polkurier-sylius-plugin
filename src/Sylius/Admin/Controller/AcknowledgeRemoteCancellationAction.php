<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Cancellation\AcknowledgeRemoteCancellation;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AcknowledgeRemoteCancellationPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "acknowledge the cancellation reported by Polkurier" (R8 S7, ADR-0016 Q2): moves a created order
 * whose last read status is `A` to history and returns the shipment to its draft.
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it sees a
 * submitted shipment, because the use case decides whether the order is remotely cancelled. Reads the
 * external_order_id the admin looked at, rendered by the status card. Flashes the outcome and redirects to the
 * page of the order (ShipmentOrderPage, ADR-0024; post/redirect/get). It never calls the Polkurier API.
 *
 * @internal
 */
final class AcknowledgeRemoteCancellationAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_REMOTE_CANCEL_ACK_PREFIX;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly AcknowledgeRemoteCancellation $acknowledge,
        private readonly AcknowledgeRemoteCancellationPresenter $presenter,
        private readonly ShipmentOrderPage $orderPage,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     */
    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);

        $report = ($this->acknowledge)($id, (string) $request->request->get('external_order_id'), AdminActor::idFrom($this->tokenStorage));
        $result = $this->presenter->present($report);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return $this->orderPage->redirect($id, (string) $request->request->get('external_order_id'));
    }
}
