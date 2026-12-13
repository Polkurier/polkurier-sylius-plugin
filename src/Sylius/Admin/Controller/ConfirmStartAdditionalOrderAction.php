<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\ShipmentSubmissionView;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Admin page "confirm an additional parcel" for a shipment whose slot holds a created Polkurier order (ADR-0024 S3,
 * ADR-0013 D13: GET confirms, POST executes).
 *
 * GET only, administrators only (ShipmentDraftAccess). Explains what the action does before anything changes: the
 * first order stays live and is paid separately from the next one, cash on delivery and insurance are not carried
 * over, the parcels must be filled in again, and the alternative is to cancel the order and send it again with several
 * parcels. Carries the form that POSTs to StartAdditionalOrderAction with the order's external_order_id and the
 * confirmation checkbox. Refuses up front, with the use case's flash and a redirect to the draft page, what the POST
 * would refuse anyway: submission switched off (H14), no effectively `created` slot order (H2), an order cancelled in
 * Polkurier (H3) or Sylius states that no longer allow an order (ADR-0014 D1). Never calls the Polkurier API; the
 * page shows order data, so the response is private and no-store.
 *
 * @internal
 */
final class ConfirmStartAdditionalOrderAction
{
    private const FLASH_KEY = 'polkurier_sylius.shipment_additional.refused.';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly DetachedOrdersProvider $detachedOrders,
        private readonly ClockInterface $clock,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
        private readonly bool $enabled,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     *
     * @return Response the confirmation page, or a redirect to the draft page with an error flash
     */
    public function __invoke(Request $request, int $id): Response
    {
        $shipment = $this->access->shipment($id);
        if (!$this->enabled) {
            return $this->redirect($request, $id, 'disabled');
        }

        $now = $this->clock->now();
        $record = $this->submissions->lookup($id)->record;
        if (null === $record || ShipmentRecord::STATE_CREATED !== $record->effectiveState($now)) {
            return $this->redirect($request, $id, 'not_created');
        }
        if (PolkurierOrderStatus::Cancelled === $record->status->status()) {
            return $this->redirect($request, $id, 'remotely_cancelled');
        }
        if (!ShipmentDraftPageRenderer::eligibility($shipment)->isOpen()) {
            return $this->redirect($request, $id, 'not_editable');
        }

        $view = ShipmentSubmissionView::of($record, [], $now);
        $response = new Response($this->twig->render('@PolkurierSyliusPlugin/admin/shipment_submission/confirm_additional.html.twig', [
            'shipment' => $shipment,
            'order' => $shipment->getOrder(),
            'record' => $record,
            'view' => $view,
            'production' => $view->isProduction(),
            'other_orders' => array_map(
                static fn (ShipmentRecord $other): ShipmentSubmissionView => ShipmentSubmissionView::of($other, [], $now),
                $this->detachedOrders->of($id)->orders,
            ),
            'csrf_token_id' => StartAdditionalOrderAction::CSRF_TOKEN_PREFIX . $id,
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function redirect(Request $request, int $id, string $refusal): RedirectResponse
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $this->translator->trans(self::FLASH_KEY . $refusal, [], 'flashes'));
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
