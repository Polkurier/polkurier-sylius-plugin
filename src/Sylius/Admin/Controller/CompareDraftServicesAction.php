<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Draft\CompareDraftServices;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceComparisonPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin action "compare prices of all services" on a shipment draft (ADR-0014 W6c).
 *
 * POST only, with a CSRF token bound to the shipment id, and only for administrators (checked by
 * ShipmentDraftAccess before the shipment is loaded; a shipment that was already submitted is refused there).
 * Prices the saved draft with every service of the active account through CompareDraftServices and renders the
 * normal draft page (200, private and no-store) with the comparison table; nothing is stored and the page is
 * not redirected, so a reload does not repeat the API call. The page offers a "pick" button per priced row that
 * saves the draft with that service (UpdateShipmentDraftAction). A draft that is no longer editable is redirected
 * to its page with the usual flash. Submitted form data other than the token is never read. The session lock is
 * released before the API call (ADR-0019 PERF-07).
 *
 * @internal
 */
final class CompareDraftServicesAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::COMPARE_DRAFT_PREFIX;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly CompareDraftServices $compare,
        private readonly ServiceComparisonPresenter $presenter,
        private readonly ShipmentDraftPageRenderer $renderer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    public function __invoke(Request $request, int $id): Response
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX);
        $channelCode = $this->access->channelCodeOf($shipment);

        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('error', $this->translator->trans('polkurier_sylius.shipment_draft.edit.not_editable', [], 'flashes'));
            }

            return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
        }

        $this->sessionRelease->release();
        $report = ($this->compare)($this->drafts->forShipment($shipment), $channelCode);

        return $this->renderer->render($shipment, comparison: $this->presenter->present($report));
    }
}
