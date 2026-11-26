<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Cancellation\CheckCancellation;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CancellationCheckPresenter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "check the cancellation in Polkurier" on a shipment whose cancellation has an unknown result
 * (R6b, ADR-0013, decision G5).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it must see
 * a submitted shipment, because only a submitted one can be checked. A button needs no confirmation, so the
 * only field besides the token is the external_order_id of the attempt the admin is looking at, which the use
 * case compares with the recorded one. Runs CheckCancellation once (one get_orders call), flashes the outcome
 * and redirects to the draft page (post/redirect/get).
 *
 * @internal
 */
final class CheckCancellationAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_shipment_cancel_check_';

    /** Seconds the request may run: one get_orders call, bounded by the SDK executor (55 s). */
    private const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly CheckCancellation $check,
        private readonly CancellationCheckPresenter $presenter,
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

        $report = ($this->check)($id, $channelCode, (string) $request->request->get('external_order_id'), $this->adminId());
        $result = $this->presenter->present($report);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }

    /** Id of the signed-in admin user for the check's audit trail (D17); null when the user has none. */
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
