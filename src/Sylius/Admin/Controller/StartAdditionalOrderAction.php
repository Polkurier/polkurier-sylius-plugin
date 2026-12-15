<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Submission\StartAdditionalOrder;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\StartAdditionalOrderPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "send an additional parcel" on a shipment whose slot holds a created Polkurier order (ADR-0024 S3).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it must see a
 * submitted shipment, because only a created order can be detached. Reads the two fields the confirmation page
 * (ConfirmStartAdditionalOrderAction) renders: the external_order_id the admin looked at and the ticked confirmation.
 * Runs StartAdditionalOrder, which detaches the order without calling the Polkurier API, flashes its outcome and
 * redirects to the shipment's draft page (post/redirect/get): after a success it holds the draft of the additional
 * parcel and lists the detached order, after a refusal it still shows the order.
 *
 * @internal
 */
final class StartAdditionalOrderAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_ADDITIONAL_PREFIX;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly StartAdditionalOrder $start,
        private readonly StartAdditionalOrderPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     */
    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);

        $report = ($this->start)(
            $id,
            (string) $request->request->get('external_order_id'),
            '1' === (string) $request->request->get('confirmed'),
            AdminActor::idFrom($this->tokenStorage),
        );
        $result = $this->presenter->present($report);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
