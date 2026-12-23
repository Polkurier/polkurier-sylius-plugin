<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Draft\RecipientPointChange;
use Polkurier\SyliusPlugin\Application\Draft\RecipientPointChangeOutcome;
use Polkurier\SyliusPlugin\Application\PickupPoint\PointsMapOpening;
use Polkurier\SyliusPlugin\Application\PickupPoint\PointsMapOutcome;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Messages of the "change recipient point" admin action on a shipment draft (ADR-0011 P11, ADR-0014 W7c).
 *
 * Sylius admin presenter shared by the POST action (ChangeRecipientPointAction, flash after the redirect) and the
 * live recipient point card (ShipmentDraftRecipientPointComponent, message in the card), so both say the same thing.
 * Built from OverrideRecipientPoint's outcome: the point name only on success (a public carrier label), the error
 * category and correlation id on failure. The point id typed by the admin is never echoed. Also words why the points
 * map of the card could not open (OpenRecipientPointMap, ADR-0012); never the map token.
 *
 * @internal
 */
final class RecipientPointChangePresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_draft.recipient_point.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for the outcome of one change attempt: success only when the point was saved.
     *
     * @param RecipientPointChange $change outcome of OverrideRecipientPoint::change()
     */
    public function present(RecipientPointChange $change): ActionResult
    {
        return match ($change->outcome) {
            RecipientPointChangeOutcome::Saved => new ActionResult('success', $this->trans(self::KEY . 'saved', ['%name%' => (string) $change->pointName])),
            RecipientPointChangeOutcome::Failed => new ActionResult('error', $this->trans(self::KEY . 'failed', [
                '%message%' => null === $change->errorCategory ? '' : $this->translator->trans($change->errorCategory->translationKey()),
                '%correlation_id%' => $change->correlationId,
            ])),
            default => new ActionResult('error', $this->trans(self::KEY . $change->outcome->value)),
        };
    }

    /**
     * Message of the restore button.
     *
     * @param bool $restored whether an admin point was removed (false: the draft already used the customer's point)
     */
    public function restored(bool $restored): ActionResult
    {
        return new ActionResult('success', $this->trans(self::KEY . ($restored ? 'restored' : 'nothing_to_restore')));
    }

    /** The submitted point id or form fields were malformed; nothing was saved or asked. */
    public function invalid(): ActionResult
    {
        return new ActionResult('error', $this->trans(self::KEY . 'invalid'));
    }

    /** The draft was saved by someone else since the page was shown; nothing was saved. */
    public function conflict(): ActionResult
    {
        return new ActionResult('error', $this->trans('polkurier_sylius.shipment_draft.edit.conflict'));
    }

    /** The shipment can no longer be edited (state of the order or shipment); nothing was saved. */
    public function notEditable(): ActionResult
    {
        return new ActionResult('error', $this->trans('polkurier_sylius.shipment_draft.edit.not_editable'));
    }

    /**
     * Message of the card when the points map could not open; the admin can still type the point id.
     *
     * @param PointsMapOpening $opening outcome of OpenRecipientPointMap::open() other than Ready
     */
    public function mapOpening(PointsMapOpening $opening): ActionResult
    {
        return match ($opening->outcome) {
            PointsMapOutcome::Failed => new ActionResult('error', $this->trans(self::KEY . 'map.failed', [
                '%message%' => null === $opening->errorCategory ? '' : $this->translator->trans($opening->errorCategory->translationKey()),
                '%correlation_id%' => $opening->correlationId,
            ])),
            PointsMapOutcome::NotPointService => new ActionResult('error', $this->trans(self::KEY . 'map.not_point_service')),
            PointsMapOutcome::NotConfigured => new ActionResult('error', $this->trans(self::KEY . 'map.not_configured', ['%correlation_id%' => $opening->correlationId])),
            // A ready opening is never shown; should one get here, "try again" is the honest answer.
            PointsMapOutcome::CoolingDown, PointsMapOutcome::Ready => new ActionResult('error', $this->trans(self::KEY . 'map.cooling_down')),
        };
    }

    /** The points map is switched off (`admin_points_map.enabled`); nothing was asked. */
    public function mapUnavailable(): ActionResult
    {
        return new ActionResult('error', $this->trans(self::KEY . 'map.disabled'));
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, self::DOMAIN);
    }
}
