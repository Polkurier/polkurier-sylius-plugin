<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\PickupPoint\PointsMapOpening;
use Polkurier\SyliusPlugin\Application\PickupPoint\PointsMapOutcome;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupOutcome;
use Polkurier\SyliusPlugin\Application\Sender\SenderPointConfirmation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Messages of the drop-off point card on the sender edit page (ADR-0037).
 *
 * Sylius admin presenter of SenderPointComponent: words the outcome of choosing a point on the map or in the
 * simulated list (ConfirmSenderPoint) and why the map could not open (OpenAdminPointsMap). It reuses the flash texts
 * of the "Confirm point" POST action (ConfirmSenderPointAction) for the same outcomes, so both paths say the same
 * thing. The point id and the map token are never echoed; the error category and correlation id are.
 *
 * @internal
 */
final class SenderPointPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.sender.point.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message of a choice that was not stored: the call failed, the point is unknown, refused or takes no parcels.
     *
     * @param SenderPointConfirmation $confirmation outcome of ConfirmSenderPoint other than a confirmed point
     */
    public function notStored(SenderPointConfirmation $confirmation): ActionResult
    {
        if (null === $confirmation->outcome) {
            return new ActionResult('error', $this->trans('failed', [
                '%message%' => null === $confirmation->errorCategory ? '' : $this->translator->trans($confirmation->errorCategory->translationKey()),
                '%correlation_id%' => $confirmation->correlationId,
            ]));
        }

        return match ($confirmation->outcome) {
            PickupPointLookupOutcome::NotFound => new ActionResult('error', $this->trans('not_found')),
            PickupPointLookupOutcome::Rejected => new ActionResult('error', $this->trans('rejected')),
            PickupPointLookupOutcome::Found => new ActionResult('error', $this->trans('not_drop_off')),
        };
    }

    /**
     * Flash after the chosen point was stored together with its confirmation.
     *
     * @param bool $simulated whether the mock transport confirmed it
     */
    public function stored(bool $simulated): ActionResult
    {
        return $simulated ? new ActionResult('info', $this->trans('chosen_simulated')) : new ActionResult('success', $this->trans('chosen'));
    }

    /** Flash when the sender was saved by someone else while the point was being checked; nothing was stored. */
    public function conflict(): ActionResult
    {
        return new ActionResult('warning', $this->trans('chosen_conflict'));
    }

    /** The point id from the map or the list has the wrong shape; nothing was asked. */
    public function invalid(): ActionResult
    {
        return new ActionResult('error', $this->trans('invalid'));
    }

    /** No drop-off network known to the plugin was chosen; nothing was asked. */
    public function networkRequired(): ActionResult
    {
        return new ActionResult('error', $this->trans('map.network_required'));
    }

    /** The points map is switched off (`admin_points_map.enabled`); nothing was asked. */
    public function mapUnavailable(): ActionResult
    {
        return new ActionResult('error', $this->trans('map.disabled'));
    }

    /**
     * Message of the card when the points map could not open; the admin can still type the point id in the form.
     *
     * @param PointsMapOpening $opening outcome of OpenAdminPointsMap::open() other than Ready
     */
    public function mapOpening(PointsMapOpening $opening): ActionResult
    {
        return match ($opening->outcome) {
            PointsMapOutcome::Failed => new ActionResult('error', $this->trans('map.failed', [
                '%message%' => null === $opening->errorCategory ? '' : $this->translator->trans($opening->errorCategory->translationKey()),
                '%correlation_id%' => $opening->correlationId,
            ])),
            PointsMapOutcome::NotPointService => new ActionResult('error', $this->trans('map.network_required')),
            PointsMapOutcome::NotConfigured => new ActionResult('error', $this->trans('map.not_configured', ['%correlation_id%' => $opening->correlationId])),
            // A ready opening is never shown; should one get here, "try again" is the honest answer.
            PointsMapOutcome::CoolingDown, PointsMapOutcome::Ready => new ActionResult('error', $this->trans('map.cooling_down')),
        };
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans(self::KEY . $key, $parameters, self::DOMAIN);
    }
}
