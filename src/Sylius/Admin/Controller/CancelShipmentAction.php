<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Cancellation\CancelShipment;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CancelShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "cancel the Polkurier order" on a created shipment (R6b, ADR-0013).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess). Like
 * ReleaseShipmentAction it sees an already submitted shipment, because the use case decides whether the order
 * may be cancelled. Reads two fields besides the token, both rendered by the confirmation page: the
 * external_order_id the admin looked at and the ticked confirmation. Runs CancelShipment (one cancel_order call
 * on the transport), flashes its outcome and redirects to the page of the order (ShipmentOrderPage: a detached order has its own, ADR-0024; post/redirect/get). Closes the session before the API call so a slow call does not block the admin's other requests (ADR-0019 PERF-07); the flash reopens it.
 *
 * @internal
 */
final class CancelShipmentAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_CANCEL_PREFIX;

    /** Seconds the request may run: one cancel_order call, bounded by the SDK executor (55 s). */
    private const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly CancelShipment $cancel,
        private readonly CancelShipmentPresenter $presenter,
        private readonly ShipmentOrderPage $orderPage,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     *
     * @throws NotFoundHttpException when the order of the shipment has no channel
     */
    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);
        $channelCode = $this->access->channelCodeOf($shipment);

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);

        $this->sessionRelease->release();
        $report = ($this->cancel)(
            $id,
            $channelCode,
            (string) $request->request->get('external_order_id'),
            '1' === (string) $request->request->get('confirmed'),
            AdminActor::idFrom($this->tokenStorage),
        );
        $result = $this->presenter->present($report);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return $this->orderPage->redirect($id, (string) $request->request->get('external_order_id'));
    }
}
