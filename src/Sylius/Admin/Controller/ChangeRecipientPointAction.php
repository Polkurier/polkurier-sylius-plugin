<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Application\Draft\InvalidDraftEditException;
use Polkurier\SyliusPlugin\Application\Draft\OverrideRecipientPoint;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\RecipientPointChangePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Admin action "change recipient point" on a shipment draft (ADR-0011 P11).
 *
 * POST only, administrators only, CSRF token bound to the shipment id (ShipmentDraftAccess). Reads three
 * fields and parses them strictly: `point_id` (a point id, PickupPoint::ID_PATTERN after trimming),
 * `restore` ("" or "1": drop the admin's point and use the customer's again) and `version` (the draft
 * version the admin saw, or empty). Anything else is refused with a flash and nothing is saved or asked.
 * OverrideRecipientPoint confirms the point with `get_courier_point` (one API call) before storing it.
 * The point id is never logged or echoed in a flash. Always redirects back to the draft page
 * (post/redirect/get). The messages come from RecipientPointChangePresenter, shared with the live recipient point
 * card (ADR-0014 W7c), which is the way the page uses this change with JavaScript. The session is released just before
 * the confirming API call (not on `restore`, which calls nothing), ADR-0019 PERF-07.
 *
 * @internal
 */
final class ChangeRecipientPointAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::RECIPIENT_POINT_PREFIX;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly OverrideRecipientPoint $override,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly RecipientPointChangePresenter $presenter,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX);
        $channelCode = $this->access->channelCodeOf($shipment);

        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            return $this->redirect($request, $id, $this->presenter->notEditable());
        }

        $input = $request->request->all();
        $restore = $input['restore'] ?? '';
        $pointId = $input['point_id'] ?? '';
        $version = self::parseVersion($input['version'] ?? '');
        if (!\in_array($restore, ['', '1'], true) || !\is_string($pointId) || false === $version) {
            return $this->redirect($request, $id, $this->presenter->invalid());
        }
        $pointId = trim($pointId);
        if ('1' !== $restore && !PickupPoint::isValidId($pointId)) {
            return $this->redirect($request, $id, $this->presenter->invalid());
        }

        try {
            $draft = $this->drafts->forShipment($shipment);
            if ('1' === $restore) {
                $restored = $this->override->restore($draft, $version);
                $this->drafts->reset();

                return $this->redirect($request, $id, $this->presenter->restored($restored));
            }

            $this->sessionRelease->release();
            $change = $this->override->change($draft, $channelCode, $pointId, $version);
            $this->drafts->reset();
        } catch (DraftConflictException) {
            $this->drafts->reset();

            return $this->redirect($request, $id, $this->presenter->conflict());
        } catch (InvalidDraftEditException) {
            return $this->redirect($request, $id, $this->presenter->invalid());
        }

        return $this->redirect($request, $id, $this->presenter->present($change));
    }

    /** Draft version the admin saw: int, null when empty, false when malformed. */
    private static function parseVersion(mixed $value): int|false|null
    {
        if ('' === $value) {
            return null;
        }

        return \is_string($value) && 1 === preg_match('/^\d{1,9}\z/', $value) ? (int) $value : false;
    }

    private function redirect(Request $request, int $id, ActionResult $result): RedirectResponse
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
