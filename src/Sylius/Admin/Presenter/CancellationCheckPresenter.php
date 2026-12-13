<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Cancellation\CancellationCheckOutcome;
use Polkurier\SyliusPlugin\Application\Cancellation\CancellationCheckReport;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "check the cancellation in Polkurier" action on a shipment whose
 * cancellation is unknown (R6b, ADR-0013). Mirrors ReconcileShipmentPresenter: the outcome decides the flash
 * type, a failure ends with its category, every message that is not a success ends with the correlation id,
 * and a note says when the mock transport only simulated the answer.
 *
 * Only codes and the order number are used: the API's own texts never reach the admin.
 *
 * @internal
 */
final class CancellationCheckPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_cancel_check.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for the outcome of one check.
     *
     * @param CancellationCheckReport $report what CheckCancellation ended with
     */
    public function present(CancellationCheckReport $report): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId, '%number%' => $report->orderNumber ?? ''];

        if (CancellationCheckOutcome::Cancelled === $report->outcome) {
            $message = $this->translator->trans(self::KEY . ($report->detached ? 'cancelled_detached' : 'cancelled'), $parameters, self::DOMAIN);
            $message .= match ($report->tracking) {
                TrackingClear::Cleared => ' ' . $this->translator->trans(self::KEY . 'tracking_cleared', $parameters, self::DOMAIN),
                TrackingClear::Shipped => ' ' . $this->translator->trans(self::KEY . 'tracking_kept_shipped', $parameters, self::DOMAIN),
                default => '',
            };
            if ($report->simulated) {
                $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
            }

            return new ActionResult('success', $message);
        }

        $type = match ($report->outcome) {
            CancellationCheckOutcome::StillActive, CancellationCheckOutcome::NotFound, CancellationCheckOutcome::Ambiguous => 'warning',
            default => 'error',
        };
        $message = match ($report->outcome) {
            CancellationCheckOutcome::StillActive => $this->translator->trans(self::KEY . 'still_active', $parameters, self::DOMAIN),
            CancellationCheckOutcome::NotFound => $this->translator->trans(self::KEY . 'not_found', $parameters, self::DOMAIN),
            CancellationCheckOutcome::Ambiguous => $this->translator->trans(self::KEY . 'ambiguous', $parameters, self::DOMAIN),
            CancellationCheckOutcome::Failed => $this->translator->trans(self::KEY . 'failed', $parameters, self::DOMAIN),
            default => $this->translator->trans(self::KEY . 'refused.' . ($report->refusal?->value ?? 'unknown'), $parameters, self::DOMAIN),
        };

        if (null !== $report->failure) {
            $message .= ' ' . $this->translator->trans($report->failure->category->translationKey());
        }
        if ($report->simulated) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
        }

        return new ActionResult($type, $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }
}
