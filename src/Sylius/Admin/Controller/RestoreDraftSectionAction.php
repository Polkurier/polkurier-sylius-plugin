<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Application\Draft\DraftSection;
use Polkurier\SyliusPlugin\Application\Draft\RestoreDraftSection;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin action behind the "Restore" button of a draft card (ADR-0014 D10, W2b): puts one section of the
 * stored draft back on the order and channel values through RestoreDraftSection.
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (checked by
 * ShipmentDraftAccess before the shipment is loaded). The `section` field comes from the clicked button
 * and must be a DraftSection value; `version` is the stored version the admin saw, a stale one is a
 * conflict. Always redirects back to the draft page with a flash, like ResetShipmentDraftAction.
 *
 * @internal
 */
final class RestoreDraftSectionAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::RESTORE_DRAFT_SECTION_PREFIX;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly RestoreDraftSection $restore,
        private readonly ShipmentDraftProvider $drafts,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param Request $request POST with `_csrf_token`, `section` and `version`
     * @param int     $id      Sylius shipment id
     *
     * @return RedirectResponse back to the draft page
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-admin or a bad CSRF token
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException     for an unknown shipment
     */
    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX);

        $section = DraftSection::tryFrom((string) $request->request->get('section', ''));
        $version = $request->request->get('version');
        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            [$type, $key] = ['error', 'polkurier_sylius.shipment_draft.edit.not_editable'];
        } elseif (null === $section) {
            [$type, $key] = ['error', 'polkurier_sylius.shipment_draft.edit.unknown_section'];
        } elseif (!\is_string($version) || !ctype_digit($version)) {
            [$type, $key] = ['error', 'polkurier_sylius.shipment_draft.edit.conflict'];
        } else {
            try {
                [$type, $key] = ($this->restore)($id, $section, (int) $version)
                    ? ['success', 'polkurier_sylius.shipment_draft.edit.section_restored']
                    : ['info', 'polkurier_sylius.shipment_draft.edit.section_unchanged'];
            } catch (DraftConflictException) {
                [$type, $key] = ['error', 'polkurier_sylius.shipment_draft.edit.conflict'];
            }
            $this->drafts->reset();
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $this->translator->trans($key, [], 'flashes'));
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
