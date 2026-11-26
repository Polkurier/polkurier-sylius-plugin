<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Application\Draft\InvalidDraftEditException;
use Polkurier\SyliusPlugin\Application\Pickup\ChoosePickupWindow;
use Polkurier\SyliusPlugin\Application\Pickup\PickupChoice;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupDay;
use Polkurier\SyliusPlugin\Application\Port\Result\TimeWindow;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin action "choose courier pickup" on a shipment draft (ADR-0011 P10).
 *
 * POST only, administrators only, CSRF token bound to the shipment id (ShipmentDraftAccess). Reads three
 * fields and parses them strictly: `slot` ("", "Y-m-d" or "Y-m-d|H:i|H:i"), `no_courier_order` ("",
 * "1" or "0"; empty follows the carrier default) and `version` (the draft version the admin saw, or empty).
 * Anything else is refused with a flash and nothing is saved. The ChoosePickupWindow use case then checks
 * the choice against the cached windows. Always redirects back to the draft page (post/redirect/get).
 *
 * @internal
 */
final class ChoosePickupWindowAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_pickup_choice_';

    private const FLASH = 'polkurier_sylius.shipment_draft.pickup_choice.';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly ChoosePickupWindow $choose,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX);
        $channelCode = $shipment->getOrder()?->getChannel()?->getCode();
        if (null === $channelCode) {
            throw new NotFoundHttpException();
        }

        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.not_editable');
        }

        $input = $request->request->all();
        $choice = self::parseChoice($input['slot'] ?? '', $input['no_courier_order'] ?? '');
        $version = self::parseVersion($input['version'] ?? '');
        if (null === $choice || false === $version) {
            return $this->redirect($request, $id, 'error', self::FLASH . 'invalid');
        }

        try {
            ($this->choose)($this->drafts->forShipment($shipment), $channelCode, $choice, $version);
            $this->drafts->reset();
        } catch (DraftConflictException) {
            $this->drafts->reset();

            return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.conflict');
        } catch (InvalidDraftEditException) {
            return $this->redirect($request, $id, 'error', self::FLASH . 'invalid');
        }

        $saved = match (true) {
            true === $choice->noCourierOrder => 'saved_no_courier',
            null !== $choice->date => 'saved',
            default => 'cleared',
        };

        return $this->redirect($request, $id, 'success', self::FLASH . $saved);
    }

    /** Strict parse of the two choice fields; null when either one is not an allowed value. */
    private static function parseChoice(mixed $slot, mixed $noCourierOrder): ?PickupChoice
    {
        if (!\is_string($slot) || !\is_string($noCourierOrder)) {
            return null;
        }

        $flag = match ($noCourierOrder) {
            '' => null,
            '1' => true,
            '0' => false,
            default => 'invalid',
        };
        if ('invalid' === $flag) {
            return null;
        }

        if ('' === $slot) {
            return new PickupChoice($flag);
        }

        $parts = explode('|', $slot);
        if (!\in_array(\count($parts), [1, 3], true) || !self::isDate($parts[0])) {
            return null;
        }
        if (1 === \count($parts)) {
            return new PickupChoice($flag, $parts[0]);
        }
        if (1 !== preg_match(TimeWindow::TIME_PATTERN, $parts[1]) || 1 !== preg_match(TimeWindow::TIME_PATTERN, $parts[2]) || $parts[1] >= $parts[2]) {
            return null;
        }

        return new PickupChoice($flag, $parts[0], $parts[1], $parts[2]);
    }

    private static function isDate(string $value): bool
    {
        if (1 !== preg_match(PickupDay::DATE_PATTERN, $value)) {
            return false;
        }

        return checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    /** Draft version the admin saw: int, null when empty, false when malformed. */
    private static function parseVersion(mixed $value): int|false|null
    {
        if ('' === $value) {
            return null;
        }

        return \is_string($value) && 1 === preg_match('/^\d{1,9}\z/', $value) ? (int) $value : false;
    }

    private function redirect(Request $request, int $id, string $type, string $messageKey): RedirectResponse
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $this->translator->trans($messageKey, [], 'flashes'));
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
