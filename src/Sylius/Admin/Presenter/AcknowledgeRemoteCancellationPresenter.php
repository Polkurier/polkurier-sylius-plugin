<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Cancellation\AcknowledgeRemoteCancellationReport;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of acknowledging a cancellation reported by Polkurier (R8 S7): the order whose last
 * read status is `A` was moved to history and the shipment returned to its draft.
 *
 * Mirrors ResolveCancellationPresenter. Success says the order is in history and, as for the manual resolution,
 * what happened to the Sylius tracking code; a refusal is an error ending with the correlation id. Only codes and
 * the order number are used, never API texts.
 *
 * @internal
 */
final class AcknowledgeRemoteCancellationPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_remote_cancel_ack.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for one acknowledgement.
     *
     * @param AcknowledgeRemoteCancellationReport $report what AcknowledgeRemoteCancellation ended with
     */
    public function present(AcknowledgeRemoteCancellationReport $report): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId, '%number%' => $report->orderNumber ?? ''];

        if ($report->isAcknowledged()) {
            $message = $this->translator->trans(self::KEY . ($report->detached ? 'acknowledged_detached' : 'acknowledged'), $parameters, self::DOMAIN);
            $message .= match ($report->tracking) {
                TrackingClear::Cleared => ' ' . $this->translator->trans(self::KEY . 'tracking_cleared', $parameters, self::DOMAIN),
                TrackingClear::Shipped => ' ' . $this->translator->trans(self::KEY . 'tracking_kept_shipped', $parameters, self::DOMAIN),
                default => '',
            };

            return new ActionResult('success', $message);
        }

        $message = $this->translator->trans(self::KEY . 'refused.' . $report->refusal?->value, $parameters, self::DOMAIN);

        return new ActionResult('error', $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }
}
