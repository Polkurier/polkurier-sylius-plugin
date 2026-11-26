<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Submission\ReconcileOutcome;
use Polkurier\SyliusPlugin\Application\Submission\ReconcileReport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "check in Polkurier" action on an unknown shipment from its report (R6
 * S3, ADR-0013). Mirrors CreateShipmentPresenter: the outcome decides the flash type, a failure ends with
 * its category, every message that did not succeed ends with the correlation id that leads to the log
 * entries, and a note says when the mock transport only simulated the answer.
 *
 * Only codes and order numbers are used: the API's own texts never reach the admin. The order numbers of an
 * ambiguous check are shown so the admin can look them up in the Polkurier panel.
 *
 * @internal
 */
final class ReconcileShipmentPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_reconcile.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for the outcome of one check.
     *
     * @param ReconcileReport $report what ReconcileShipment ended with
     */
    public function present(ReconcileReport $report): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId];

        if (ReconcileOutcome::Reconciled === $report->outcome) {
            return $this->reconciled($report, $parameters);
        }

        $type = match ($report->outcome) {
            ReconcileOutcome::NotFound, ReconcileOutcome::FoundCancelled, ReconcileOutcome::Ambiguous => 'warning',
            default => 'error',
        };
        $message = match ($report->outcome) {
            ReconcileOutcome::NotFound => $this->translator->trans(self::KEY . 'not_found', $parameters, self::DOMAIN),
            ReconcileOutcome::FoundCancelled => $this->translator->trans(self::KEY . 'found_cancelled', $parameters, self::DOMAIN),
            ReconcileOutcome::Ambiguous => $this->ambiguous($report, $parameters),
            ReconcileOutcome::Failed => $this->translator->trans(self::KEY . 'failed', $parameters, self::DOMAIN),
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

    /** @param array<string, string> $parameters */
    private function reconciled(ReconcileReport $report, array $parameters): ActionResult
    {
        $order = $report->order;
        if (null === $order) {
            throw new \LogicException('A reconciled report always carries the order.');
        }

        $message = $this->translator->trans(self::KEY . 'reconciled', $parameters + [
            '%number%' => $order->orderNumber,
            '%waybills%' => (string) \count($order->waybills),
        ], self::DOMAIN);
        if ($report->simulated) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
        }

        return new ActionResult('success', $message);
    }

    /** @param array<string, string> $parameters */
    private function ambiguous(ReconcileReport $report, array $parameters): string
    {
        if ([] === $report->orderNumbers) {
            return $this->translator->trans(self::KEY . 'ambiguous', $parameters, self::DOMAIN);
        }

        return $this->translator->trans(self::KEY . 'ambiguous_numbers', $parameters + ['%numbers%' => implode(', ', $report->orderNumbers)], self::DOMAIN);
    }
}
