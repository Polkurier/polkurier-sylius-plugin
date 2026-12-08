<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Application\Draft\CompareDraftServices;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CompareDraftServicesAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\QuoteShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftQuoter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceComparisonPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceComparisonView;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Compare prices" card of an editable shipment draft as a live component (ADR-0014 W6d, W7b, ADR-0010).
 *
 * Sylius admin adapter over CompareDraftServices: the `compare` action prices the saved draft with every service of
 * the channel's active account and re-renders only this card, instead of the whole page like the POST fallback
 * (CompareDraftServicesAction). The action checks the administrator role and the same CSRF token as the fallback
 * before the shipment is loaded. The first render may get a comparison from the page (the fallback's answer).
 * The "Pick" buttons stay submit buttons of the main draft form (field `pick_service`), so picking a service saves
 * the draft through UpdateShipmentDraftAction as before. The `quote` action prices the saved draft with its current
 * service through ShipmentDraftQuoter, like QuoteShipmentDraftAction (the fallback without JavaScript, with its own
 * CSRF token), and shows the result in the card. Only the shipment id, the form ids and the quotable flag of the page
 * are props: no draft data, price or login reaches the browser state.
 *
 * @internal
 */
#[AsLiveComponent]
final class ShipmentDraftServiceComparisonComponent
{
    use DefaultActionTrait;

    #[LiveProp]
    public ?int $shipmentId = null;

    /** Id of the main draft form, named by the "Pick" buttons. */
    #[LiveProp]
    public string $mainFormId = '';

    /** Id of the empty compare form of the page, posted by "Compare prices" without JavaScript. */
    #[LiveProp]
    public string $compareFormId = '';

    /** Id of the empty quote form of the page, posted by "Quote the saved draft" without JavaScript. */
    #[LiveProp]
    public string $quoteFormId = '';

    /** Whether the saved draft had no blocking problem when the page was rendered; shows the quote button. */
    #[LiveProp]
    public bool $quotable = false;

    /** The comparison shown; passed by the page on the first render, set by `compare` in a live request. */
    public ?ServiceComparisonView $comparison = null;

    /** Result of the last live `quote` action; null until the button is used. */
    public ?ActionResult $quote = null;

    /** Whether the draft can still be edited; false once the shipment was submitted or locked in the meantime. */
    public bool $editable = true;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly CompareDraftServices $compare,
        private readonly ServiceComparisonPresenter $presenter,
        private readonly ShipmentDraftQuoter $quoter,
        private readonly LiveSessionRelease $session,
    ) {
    }

    /**
     * The "Compare prices" button: like CompareDraftServicesAction, with the table rendered in the card only.
     * A shipment submitted or locked since the page was shown renders the card as not editable, without an API call.
     *
     * @param string $token CSRF token issued for this shipment (CompareDraftServicesAction::CSRF_TOKEN_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the shipment or its channel is unknown
     */
    #[LiveAction]
    public function compare(#[LiveArg] string $token): void
    {
        $this->comparison = null;
        $target = $this->editableShipment($token, CompareDraftServicesAction::CSRF_TOKEN_PREFIX);
        if (null === $target) {
            return;
        }
        $draft = $this->drafts->forShipment($target[0]);

        $this->session->release();
        $this->comparison = $this->presenter->present(($this->compare)($draft, $target[1]));
    }

    /**
     * The "Quote the saved draft" button: like QuoteShipmentDraftAction, with the result shown in the card instead of a
     * flash message. Prices the saved draft, not values typed into the form and not saved yet (W7b-D1).
     *
     * @param string $token CSRF token issued for this shipment (QuoteShipmentDraftAction::CSRF_TOKEN_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the shipment or its channel is unknown
     */
    #[LiveAction]
    public function quote(#[LiveArg] string $token): void
    {
        $this->quote = null;
        $target = $this->editableShipment($token, QuoteShipmentDraftAction::CSRF_TOKEN_PREFIX);
        if (null === $target) {
            return;
        }

        $this->session->release();
        $this->quote = $this->quoter->result($target[0], $target[1]);
    }

    /** CSRF token id of the compare action, for the template. */
    public function tokenId(): string
    {
        return CompareDraftServicesAction::CSRF_TOKEN_PREFIX . (int) $this->shipmentId;
    }

    /** CSRF token id of the quote action, for the template. */
    public function quoteTokenId(): string
    {
        return QuoteShipmentDraftAction::CSRF_TOKEN_PREFIX . (int) $this->shipmentId;
    }

    /**
     * The shipment and its channel code after the role and token checks; null (card locked) when the shipment was
     * submitted or locked since the page was shown.
     *
     * @return array{0: ShipmentInterface, 1: string}|null
     */
    private function editableShipment(string $token, string $tokenPrefix): ?array
    {
        try {
            $shipment = $this->access->shipmentForToken((int) $this->shipmentId, $token, $tokenPrefix);
        } catch (ConflictHttpException) {
            $this->editable = false;

            return null;
        }
        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            $this->editable = false;

            return null;
        }
        $channelCode = $shipment->getOrder()?->getChannel()?->getCode();
        if (null === $channelCode) {
            throw new NotFoundHttpException();
        }

        return [$shipment, $channelCode];
    }
}
