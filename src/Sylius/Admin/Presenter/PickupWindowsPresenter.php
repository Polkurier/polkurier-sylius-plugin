<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Pickup\PickupWindowsOutcome;
use Polkurier\SyliusPlugin\Application\Pickup\PickupWindowsReport;
use Polkurier\SyliusPlugin\Domain\Carrier\PickupRules;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "fetch pickup windows" action on a shipment draft from its report
 * (ADR-0011 P10). Follows DraftQuotePresenter: one message per outcome, the error category and the
 * correlation id on failure, a note when the mock transport only simulated the answer. Adds a hint when
 * the service needs pickup hours but no offered day has any window. The API's own error text is never
 * echoed, and no postcode or address reaches the message.
 *
 * @internal
 */
final class PickupWindowsPresenter
{
    private const DOMAIN = 'flashes';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for the outcome of one fetch attempt.
     *
     * @param PickupWindowsReport $report what the use case ended with
     * @param PickupRules|null    $rules  pickup rules of the draft; lets the presenter hint at missing hours
     */
    public function present(PickupWindowsReport $report, ?PickupRules $rules = null): ActionResult
    {
        $days = null !== $report->windows ? \count($report->windows->days) : 0;
        $parameters = ['%service%' => $report->serviceCode, '%id%' => $report->correlationId, '%days%' => (string) $days];

        [$type, $message] = match ($report->outcome) {
            PickupWindowsOutcome::Fetched => $days > 0
                ? ['success', $this->trans('fetched', $parameters)]
                : ['warning', $this->trans('empty', $parameters)],
            PickupWindowsOutcome::Cached => $days > 0
                ? ['success', $this->trans('cached', $parameters)]
                : ['warning', $this->trans('empty', $parameters)],
            PickupWindowsOutcome::NotNeeded => ['info', $this->trans('not_needed', $parameters)],
            PickupWindowsOutcome::NotReady => ['error', $this->trans('not_ready', $parameters)],
            PickupWindowsOutcome::Failed => ['error', $this->failure($report, $parameters)],
        };

        if (null !== $report->windows && true === $rules?->hoursRequired && !$this->anyWindow($report)) {
            $message .= ' ' . $this->trans('hours_hint', $parameters);
            $type = 'warning';
        }

        if ($report->isSimulated()) {
            $message .= ' ' . $this->trans('simulated', $parameters);
        }

        return new ActionResult($type, $message);
    }

    private function anyWindow(PickupWindowsReport $report): bool
    {
        foreach ($report->windows->days ?? [] as $day) {
            if ([] !== $day->windows) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $parameters */
    private function failure(PickupWindowsReport $report, array $parameters): string
    {
        $key = null !== $report->configurationProblem
            ? $report->configurationProblem->translationKey()
            : ($report->errorCategory?->translationKey() ?? 'polkurier_sylius.api_error.unknown');

        return $this->translator->trans($key) . ' ' . $this->trans('correlation', $parameters);
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, array $parameters): string
    {
        return $this->translator->trans('polkurier_sylius.shipment_draft.pickup_windows.' . $key, $parameters, self::DOMAIN);
    }
}
