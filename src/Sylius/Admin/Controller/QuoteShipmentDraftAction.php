<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftQuoter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Admin action "quote" on a shipment draft (ADR-0011, decisions 5 and 8).
 *
 * POST only, with a CSRF token bound to the shipment id, and only for administrators (checked by
 * ShipmentDraftAccess before the shipment is loaded). Prices the saved draft through ShipmentDraftQuoter
 * (shared with the "save and quote" intent of the draft form) and redirects back to the draft page (post/redirect/get) with a flash
 * message. Submitted form data other than the token is never read; the draft is rebuilt from the order.
 *
 * @internal
 */
final class QuoteShipmentDraftAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_quote_draft_';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftQuoter $quoter,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id);
        $channelCode = $shipment->getOrder()?->getChannel()?->getCode();
        if (null === $channelCode) {
            throw new NotFoundHttpException();
        }

        $this->quoter->quote($request, $shipment, $channelCode);

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
