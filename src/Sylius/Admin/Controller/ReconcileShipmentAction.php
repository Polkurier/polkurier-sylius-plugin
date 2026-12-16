<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\AutoShip\ApplyShipRule;
use Polkurier\SyliusPlugin\Application\Submission\ReconcileOutcome;
use Polkurier\SyliusPlugin\Application\Submission\ReconcileShipment;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AutoShipPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ReconcileShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "check in Polkurier" on a shipment whose order may exist but is not confirmed (R6 S3,
 * ADR-0013, decision D3).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it must
 * see a submitted shipment, because only a submitted one can be checked. Reads one field besides the
 * token: the external_order_id of the attempt the admin is looking at, which the use case compares with the
 * recorded one. The editability rules of the draft do not apply (E11). Runs ReconcileShipment once; for a
 * reconciled order it then saves the waybill in Sylius (SyncShipmentTracking, R6 S4) and adds a second
 * flash only if that needs attention. Flashes the outcome and redirects to the draft page
 * (post/redirect/get). Closes the session before the API call so a slow call does not block the admin's other requests (ADR-0019 PERF-07); the flash reopens it.
 *
 * Last, it applies the channel's order state rule (ApplyShipRule::forShipment, ADR-0034 M7) and adds a flash only when
 * the Sylius shipment was marked as shipped, was busy or failed (AutoShipPresenter).
 *
 * @internal
 */
final class ReconcileShipmentAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_RECONCILE_PREFIX;

    /** Seconds the request may run: one get_orders call, bounded by the SDK executor (55 s). */
    private const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ReconcileShipment $reconcile,
        private readonly ReconcileShipmentPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly SyncShipmentTracking $syncTracking,
        private readonly TrackingSyncPresenter $trackingPresenter,
        private readonly LiveSessionRelease $sessionRelease,
        private readonly ApplyShipRule $autoShip,
        private readonly AutoShipPresenter $autoShipPresenter,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);
        $channelCode = $this->access->channelCodeOf($shipment);

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);

        $this->sessionRelease->release();
        $report = ($this->reconcile)($id, $channelCode, (string) $request->request->get('external_order_id'), AdminActor::idFrom($this->tokenStorage));
        $result = $this->presenter->present($report);

        // The waybill goes into Sylius only after the record is safely `created` (F1, F5); a failure there never undoes the order.
        $attention = (ReconcileOutcome::Reconciled === $report->outcome)
            ? $this->trackingPresenter->attention(($this->syncTracking)($id))
            : null;

        // The channel's order state rule (ADR-0034 M7) runs last, outside the order's lock and transaction; it never undoes the order.
        $autoShipped = (ReconcileOutcome::Reconciled === $report->outcome)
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

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
