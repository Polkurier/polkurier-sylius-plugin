<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Draft\DiscardShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin action "reset to order values" (ADR-0011, decisions 5 and 8; slice P6): discards the stored
 * edits of a shipment draft through DiscardShipmentDraft.
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (checked by
 * ShipmentDraftAccess before the shipment is loaded). The "version" field is the version the admin
 * saw; a stale one is a conflict. Always redirects back to the draft page with a flash.
 *
 * @internal
 */
final class ResetShipmentDraftAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::RESET_DRAFT_PREFIX;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly DiscardShipmentDraft $discard,
        private readonly ShipmentDraftProvider $drafts,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX);

        $version = $request->request->get('version');
        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            [$type, $key] = ['error', 'polkurier_sylius.shipment_draft.edit.not_editable'];
        } elseif (!\is_string($version) || !ctype_digit($version)) {
            [$type, $key] = ['error', 'polkurier_sylius.shipment_draft.edit.conflict'];
        } else {
            try {
                ($this->discard)($id, (int) $version);
                [$type, $key] = ['success', 'polkurier_sylius.shipment_draft.edit.reset'];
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
