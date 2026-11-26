<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Submission\ReconcileOutcome;
use Polkurier\SyliusPlugin\Application\Submission\ReconcileShipment;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ReconcileShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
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
 * (post/redirect/get).
 *
 * @internal
 */
final class ReconcileShipmentAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_shipment_reconcile_';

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
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);
        $channelCode = $shipment->getOrder()?->getChannel()?->getCode();
        if (null === $channelCode) {
            throw new NotFoundHttpException();
        }

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);

        $report = ($this->reconcile)($id, $channelCode, (string) $request->request->get('external_order_id'), $this->adminId());
        $result = $this->presenter->present($report);

        // The waybill goes into Sylius only after the record is safely `created` (F1, F5); a failure there never undoes the order.
        $attention = (ReconcileOutcome::Reconciled === $report->outcome)
            ? $this->trackingPresenter->attention(($this->syncTracking)($id))
            : null;

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);

            if (null !== $attention) {
                $session->getFlashBag()->add($attention->type, $attention->message);
            }
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }

    /** Id of the signed-in admin user for the attempt's audit trail (D17); null when the user has none. */
    private function adminId(): ?int
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        if (null === $user || !method_exists($user, 'getId')) {
            return null;
        }
        $id = $user->getId();

        return \is_int($id) ? $id : null;
    }
}
