<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\AutoShip\ApplyShipRule;
use Polkurier\SyliusPlugin\Application\Status\RefreshShipmentStatus;
use Polkurier\SyliusPlugin\Application\Status\StatusRefreshOutcome;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AutoShipPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\StatusRefreshPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "refresh the status in Polkurier" on a created shipment (R8 S3, ADR-0016, decisions Q5 and Q6).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it must see a
 * submitted shipment, because only a created order has a status. A button needs no confirmation, so the only field
 * besides the token is the external_order_id of the order the admin is looking at, which the use case compares with
 * the recorded one. Runs RefreshShipmentStatus once (one get_orders call). When the refresh brought the first waybill
 * of an order that had none (R8 S4, ADR-0016 Tracking), it then saves the waybill in Sylius (SyncShipmentTracking,
 * after the use case returned, because both take the shipment lock) and adds a second flash only if that needs
 * attention. Flashes the outcome and redirects to the page of the order (ShipmentOrderPage: a detached order has its own, ADR-0024; post/redirect/get). Closes the session before the API call so a slow call does not block the admin's other requests (ADR-0019 PERF-07); the flash reopens it.
 *
 * Last, it applies the channel's order state rule (ApplyShipRule::forShipment, ADR-0034 M7) and adds a flash only when
 * the Sylius shipment was marked as shipped, was busy or failed (AutoShipPresenter).
 *
 * @internal
 */
final class RefreshShipmentStatusAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_STATUS_REFRESH_PREFIX;

    /** Seconds the request may run: one get_orders call, bounded by the SDK executor (55 s). */
    private const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly RefreshShipmentStatus $refresh,
        private readonly StatusRefreshPresenter $presenter,
        private readonly ShipmentOrderPage $orderPage,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly SyncShipmentTracking $syncTracking,
        private readonly TrackingSyncPresenter $trackingPresenter,
        private readonly LiveSessionRelease $sessionRelease,
        private readonly ApplyShipRule $autoShip,
        private readonly AutoShipPresenter $autoShipPresenter,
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
        $externalOrderId = (string) $request->request->get('external_order_id');
        $report = ($this->refresh)($id, $channelCode, $externalOrderId, AdminActor::idFrom($this->tokenStorage));
        $result = $this->presenter->present($report);

        // The lock of the refresh is released by now; a failure of the sync never undoes the refreshed status.
        $attention = (StatusRefreshOutcome::Refreshed === $report->outcome && $report->waybillFilled)
            ? $this->trackingPresenter->attention(($this->syncTracking)($id, $externalOrderId))
            : null;

        // A new status may meet the channel's order state rule (ADR-0034 M7); it runs after the refresh released its lock.
        $autoShipped = (StatusRefreshOutcome::Refreshed === $report->outcome)
            ? $this->autoShipPresenter->attention($this->autoShip->forShipment($id))
            : null;

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);

            if (null !== $attention) {
                $session->getFlashBag()->add($attention->type, $attention->message);
            }

            if (null !== $autoShipped) {
                $session->getFlashBag()->add($autoShipped->type, $autoShipped->message);
            }
        }

        return $this->orderPage->redirect($id, $externalOrderId);
    }
}
