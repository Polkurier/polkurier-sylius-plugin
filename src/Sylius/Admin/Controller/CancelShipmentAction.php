<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Cancellation\CancelShipment;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CancelShipmentPresenter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "cancel the Polkurier order" on a created shipment (R6b, ADR-0013).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess). Like
 * ReleaseShipmentAction it sees an already submitted shipment, because the use case decides whether the order
 * may be cancelled. Reads two fields besides the token, both rendered by the confirmation page: the
 * external_order_id the admin looked at and the ticked confirmation. Runs CancelShipment (one cancel_order call
 * on the transport), flashes its outcome and redirects to the draft page (post/redirect/get).
 *
 * @internal
 */
final class CancelShipmentAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_shipment_cancel_';

    /** Seconds the request may run: one cancel_order call, bounded by the SDK executor (55 s). */
    private const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly CancelShipment $cancel,
        private readonly CancelShipmentPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     *
     * @throws NotFoundHttpException when the order of the shipment has no channel
     */
    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);
        $channelCode = $shipment->getOrder()?->getChannel()?->getCode();
        if (null === $channelCode) {
            throw new NotFoundHttpException();
        }

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);

        $report = ($this->cancel)(
            $id,
            $channelCode,
            (string) $request->request->get('external_order_id'),
            '1' === (string) $request->request->get('confirmed'),
            $this->adminId(),
        );
        $result = $this->presenter->present($report);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }

    /** Id of the signed-in admin user for the attempt's audit trail (D17); null when the user has none. */
    private function adminId(): ?int
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        if (null === $user || !method_exists($user, 'getId')) {
            return null;
        }
        $id = $user->getId();

        return \is_int($id) ? $id : null;
    }
}
