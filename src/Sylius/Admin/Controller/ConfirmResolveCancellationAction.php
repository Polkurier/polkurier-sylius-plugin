<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\ShipmentSubmissionView;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Admin page "resolve the unknown cancellation by hand" (R6b, ADR-0013 D4, G7, G12).
 *
 * GET only, administrators only (ShipmentDraftAccess). For an order in `cancel_unknown` it explains the
 * situation, shows the last check and offers the choice "cancelled" or "still active" plus the
 * acknowledgement that the admin checked the order in the Polkurier panel; the form POSTs to the
 * resolve action. The query parameter `order` names a detached order of the shipment instead of its slot
 * (ADR-0024). Any other state goes back to the draft page with a flash. It never calls the
 * Polkurier API; the response is private and no-store.
 *
 * @internal
 */
final class ConfirmResolveCancellationAction
{
    /** Same value as ResolveCancellationAction::CSRF_TOKEN_PREFIX (that action is written in parallel with this page). */
    private const CSRF_TOKEN_PREFIX = 'polkurier_shipment_cancel_resolve_';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ClockInterface $clock,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     */
    public function __invoke(Request $request, int $id): Response
    {
        $shipment = $this->access->shipment($id);
        $now = $this->clock->now();

        // ADR-0024: `?order=` names a detached order of this shipment; without it the page is about the shipment's slot.
        $orderId = (string) $request->query->get('order', '');
        $record = '' === $orderId ? $this->submissions->lookup($id)->record : $this->submissions->lookupOrder($id, $orderId);
        if (null === $record || ShipmentRecord::STATE_CANCEL_UNKNOWN !== $record->effectiveState($now)) {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('error', $this->translator->trans('polkurier_sylius.shipment_cancel_resolve.refused.not_cancel_unknown', [], 'flashes'));
            }

            return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
        }

        $lastCheck = $this->submissions->lastAttempt($id, $record->externalOrderId, AttemptOperation::GetOrders);
        $view = ShipmentSubmissionView::of($record, [], $now, $lastCheck);

        $response = new Response($this->twig->render('@PolkurierSyliusPlugin/admin/shipment_submission/confirm_resolve_cancellation.html.twig', [
            'shipment' => $shipment,
            'order' => $shipment->getOrder(),
            'record' => $record,
            'view' => $view,
            'last_check' => $view->lastCheck,
            'environment' => $record->environment,
            'simulated' => $record->simulated,
            'production' => $view->isProduction(),
            'csrf_token_id' => self::CSRF_TOKEN_PREFIX . $id,
            'back_route' => $record->detached ? 'polkurier_sylius_admin_shipment_order_show' : 'polkurier_sylius_admin_shipment_draft_show',
            'back_parameters' => $record->detached ? ['id' => $id, 'order' => $record->externalOrderId] : ['id' => $id],
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
