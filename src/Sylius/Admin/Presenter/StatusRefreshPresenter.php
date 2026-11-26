<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Status\StatusRefreshOutcome;
use Polkurier\SyliusPlugin\Application\Status\StatusRefreshRefusal;
use Polkurier\SyliusPlugin\Application\Status\StatusRefreshReport;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "refresh the status in Polkurier" action on a created shipment (R8 S3, ADR-0016
 * Q5). Mirrors CancellationCheckPresenter: the outcome decides the flash type, a failure ends with its label, every
 * message that is not a success ends with the correlation id, and a note says when the mock transport only
 * simulated the answer.
 *
 * Only codes and the order number are used: the API's own texts never reach the admin. The status is shown by its
 * label; a code the plugin does not know is shown as "unknown (CODE)" (the code is a validated token).
 *
 * @internal
 */
final class StatusRefreshPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_status_refresh.';

    private const UI_KEY = 'polkurier_sylius.ui.shipment_submission.status.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for the outcome of one refresh.
     *
     * @param StatusRefreshReport $report what RefreshShipmentStatus ended with
     */
    public function present(StatusRefreshReport $report): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId, '%number%' => $report->orderNumber ?? ''];

        if (StatusRefreshOutcome::Refreshed === $report->outcome) {
            $parameters['%status%'] = $this->statusLabel($report);
            $message = $this->translator->trans(self::KEY . 'refreshed', $parameters, self::DOMAIN);
            $message .= ' ' . $this->translator->trans(self::KEY . ($report->changed ? 'changed' : 'unchanged'), $parameters, self::DOMAIN);
            if ($report->waybillFilled) {
                $message .= ' ' . $this->translator->trans(self::KEY . 'waybill_filled', $parameters, self::DOMAIN);
            }
            if ($report->simulated) {
                $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
            }

            return new ActionResult('success', $message);
        }

        $type = match ($report->outcome) {
            StatusRefreshOutcome::NotFound, StatusRefreshOutcome::OrderMismatch => 'warning',
            StatusRefreshOutcome::Failed => 'error',
            default => match ($report->refusal) {
                StatusRefreshRefusal::Busy, StatusRefreshRefusal::TooSoon => 'warning',
                default => 'error',
            },
        };
        $message = match ($report->outcome) {
            StatusRefreshOutcome::NotFound => $this->translator->trans(self::KEY . 'not_found', $parameters, self::DOMAIN),
            StatusRefreshOutcome::OrderMismatch => $this->translator->trans(self::KEY . 'order_mismatch', $parameters, self::DOMAIN),
            StatusRefreshOutcome::Failed => $this->translator->trans(self::KEY . 'failed', $parameters, self::DOMAIN),
            default => $this->translator->trans(self::KEY . 'refused.' . ($report->refusal?->value ?? 'conflict'), $parameters, self::DOMAIN),
        };

        if (null !== $report->failure && StatusRefreshOutcome::Failed === $report->outcome) {
            $message .= ' ' . $this->translator->trans(self::UI_KEY . 'failure.' . $report->failure->value);
        }
        if ($report->simulated) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
        }

        return new ActionResult($type, $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }

    private function statusLabel(StatusRefreshReport $report): string
    {
        $status = $report->status();
        if (PolkurierOrderStatus::Unknown === $status) {
            return $this->translator->trans(self::UI_KEY . 'code.unknown', ['%code%' => $report->code ?? ''], 'messages');
        }

        return $this->translator->trans(self::UI_KEY . 'code.' . $status->value, [], 'messages');
    }
}
