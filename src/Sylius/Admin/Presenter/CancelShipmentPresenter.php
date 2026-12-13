<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Cancellation\CancelOutcome;
use Polkurier\SyliusPlugin\Application\Cancellation\CancelReport;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "cancel the Polkurier order" admin action from its report (R6b, ADR-0013).
 *
 * Mirrors CreateShipmentPresenter: the outcome decides the flash type, a cancelled order may add a sentence
 * about the Sylius tracking number, an unknown outcome warns that the order may be cancelled and must not be
 * cancelled again, and every message that is not a success ends with the correlation id that leads to the log
 * entries. Only codes and the order number are used, never the API's texts or the recipient's data.
 *
 * @internal
 */
final class CancelShipmentPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_cancel.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for one cancellation.
     *
     * @param CancelReport $report      what CancelShipment ended with
     * @param string|null  $orderNumber Polkurier order number named in the message; falls back to the report's
     */
    public function present(CancelReport $report, ?string $orderNumber = null): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId, '%number%' => $orderNumber ?? $report->orderNumber ?? ''];

        if (CancelOutcome::Cancelled === $report->outcome) {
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
            CancelOutcome::Unknown => 'warning',
            default => 'error',
        };
        $message = match ($report->outcome) {
            CancelOutcome::NotSent => $this->translator->trans(self::KEY . 'not_sent', $parameters, self::DOMAIN),
            CancelOutcome::Rejected => $this->translator->trans(self::KEY . 'rejected', $parameters, self::DOMAIN),
            CancelOutcome::Unknown => $this->translator->trans(self::KEY . 'unknown', $parameters, self::DOMAIN),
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
