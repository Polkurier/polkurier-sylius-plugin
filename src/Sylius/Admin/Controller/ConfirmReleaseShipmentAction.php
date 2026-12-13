<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseEligibility;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\UnknownOutcomeKind;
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
 * Admin page "confirm releasing the shipment" for a submission of unknown outcome (R6 S3, ADR-0013).
 *
 * GET only, administrators only. Shows what was sent, the external order id to look for in the Polkurier
 * panel, the environment, the last `get_orders` check, the verdict of ReleaseEligibility and the UnknownOutcomeKind
 * of the last create_order failure (ADR-0029, K4: CARRIER_ERROR / ORDER_OUTCOME_UNKNOWN), and carries
 * the form that POSTs to ReleaseShipmentAction. A shipment whose outcome is not unknown (or whose row
 * cannot be read) goes back to the draft page with a flash. It never calls the Polkurier API; the page
 * shows the frozen request, so the response is private and no-store.
 *
 * @internal
 */
final class ConfirmReleaseShipmentAction
{
    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ReleaseEligibility $eligibility,
        private readonly ClockInterface $clock,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request, int $id): Response
    {
        $shipment = $this->access->shipment($id);
        $now = $this->clock->now();

        $lookup = $this->submissions->lookup($id);
        if ($lookup->blocked) {
            return $this->redirect($request, $id, 'polkurier_sylius.shipment_release.refused.blocked');
        }
        $record = $lookup->record;
        if (null === $record || ShipmentRecord::STATE_UNKNOWN !== $record->effectiveState($now)) {
            return $this->redirect($request, $id, 'polkurier_sylius.shipment_release.refused.not_unknown');
        }

        $lastCheck = $this->submissions->lastAttempt($id, $record->externalOrderId, AttemptOperation::GetOrders);
        $kind = UnknownOutcomeKind::ofFailure($this->submissions->lastAttempt($id, $record->externalOrderId, AttemptOperation::CreateOrder)?->failure);

        $response = new Response($this->twig->render('@PolkurierSyliusPlugin/admin/shipment_submission/confirm_release.html.twig', [
            'shipment' => $shipment,
            'order' => $shipment->getOrder(),
            'view' => ShipmentSubmissionView::of($record, [], $now),
            'record' => $record,
            'last_check' => $lastCheck,
            'verdict' => $this->eligibility->verdict($record, $lastCheck, $now, $kind),
            'unknown_kind' => $kind,
            'csrf_token_id' => ReleaseShipmentAction::CSRF_TOKEN_PREFIX . $id,
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function redirect(Request $request, int $id, string $flashKey): RedirectResponse
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $this->translator->trans($flashKey, [], 'flashes'));
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
