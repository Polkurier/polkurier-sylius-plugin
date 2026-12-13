<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Cancellation\ResolveCancellationOutcome;
use Polkurier\SyliusPlugin\Application\Cancellation\ResolveCancellationReport;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the manual resolution of an unknown cancellation (R6b, ADR-0013): the admin
 * declared, after checking the Polkurier panel, that the order is cancelled or still active.
 *
 * Mirrors ReleaseShipmentPresenter. The resolution rests on the admin's word, so a "cancelled" declaration
 * is shown as a success but never claims Polkurier confirmed it; refusals are errors ending with the
 * correlation id. Only codes and the order number are used.
 *
 * @internal
 */
final class ResolveCancellationPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_cancel_resolve.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for one manual resolution.
     *
     * @param ResolveCancellationReport $report what ResolveCancellation ended with
     */
    public function present(ResolveCancellationReport $report): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId, '%number%' => $report->orderNumber ?? ''];

        if (ResolveCancellationOutcome::Cancelled === $report->outcome) {
            $message = $this->translator->trans(self::KEY . ($report->detached ? 'cancelled_detached' : 'cancelled'), $parameters, self::DOMAIN);
            $message .= match ($report->tracking) {
                TrackingClear::Cleared => ' ' . $this->translator->trans(self::KEY . 'tracking_cleared', $parameters, self::DOMAIN),
                TrackingClear::Shipped => ' ' . $this->translator->trans(self::KEY . 'tracking_kept_shipped', $parameters, self::DOMAIN),
                default => '',
            };

            return new ActionResult('success', $message);
        }

        if (ResolveCancellationOutcome::StillActive === $report->outcome) {
            return new ActionResult('warning', $this->translator->trans(self::KEY . 'still_active', $parameters, self::DOMAIN));
        }

        $message = $this->translator->trans(self::KEY . 'refused.' . ($report->refusal?->value ?? 'unknown'), $parameters, self::DOMAIN);

        return new ActionResult('error', $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }
}
