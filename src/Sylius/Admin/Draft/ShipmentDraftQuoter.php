<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Draft;

use Polkurier\SyliusPlugin\Application\Draft\QuoteShipmentDraft;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\DraftQuotePresenter;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * Prices the saved draft of a shipment and reports the outcome as a flash message (ADR-0011 D5, ADR-0014 W2a).
 *
 * Sylius admin adapter shared by the three ways an admin asks for a quote: the standalone "quote" action, the
 * "save and quote" intent of the draft form and the live quote of the comparison card (ADR-0014 W7b). All must price
 * the same thing in the same way, so the
 * draft lookup, the read-only QuoteShipmentDraft use case and DraftQuotePresenter are called here only.
 * Access and CSRF checks stay with the calling action.
 *
 * @internal
 */
final class ShipmentDraftQuoter
{
    public function __construct(
        private readonly ShipmentDraftProvider $drafts,
        private readonly QuoteShipmentDraft $quote,
        private readonly DraftQuotePresenter $presenter,
    ) {
    }

    /**
     * Quotes the shipment's current draft (one API call when the draft is quotable, none otherwise) and adds
     * the presented outcome to the session's flash bag.
     *
     * @param Request           $request     request whose session receives the flash message
     * @param ShipmentInterface $shipment    shipment already authorized by the caller
     * @param string            $channelCode channel of the shipment's order; selects the API profile
     */
    public function quote(Request $request, ShipmentInterface $shipment, string $channelCode): void
    {
        $result = $this->result($shipment, $channelCode);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }
    }

    /**
     * Quotes the shipment's current draft (one API call when the draft is quotable, none otherwise) and returns the
     * presented outcome, for a caller that shows it in place instead of as a flash message (the live quote).
     *
     * @param ShipmentInterface $shipment    shipment already authorized by the caller
     * @param string            $channelCode channel of the shipment's order; selects the API profile
     */
    public function result(ShipmentInterface $shipment, string $channelCode): ActionResult
    {
        return $this->presenter->present(($this->quote)($this->drafts->forShipment($shipment), $channelCode));
    }
}
