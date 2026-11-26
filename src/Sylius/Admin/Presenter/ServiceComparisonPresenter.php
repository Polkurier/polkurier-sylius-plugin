<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Draft\ServiceComparisonOutcome;
use Polkurier\SyliusPlugin\Application\Draft\ServiceComparisonReport;
use Polkurier\SyliusPlugin\Application\Draft\ServiceComparisonRow;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns the report of CompareDraftServices into the view of the price comparison card on the draft page
 * (ADR-0014 W6c). Follows DraftQuotePresenter: translated status per outcome, the error category or
 * configuration problem and the correlation id on failure (same keys), a note when the mock transport only
 * simulated the answer, and prices formatted by MoneyFormatter. Only the report is read; the output holds no
 * personal data and no credentials. Texts are plain, the template escapes them.
 *
 * @internal
 */
final class ServiceComparisonPresenter
{
    private const FLASHES = 'flashes';

    private const KEY = 'polkurier_sylius.ui.shipment_draft.comparison.';

    private readonly MoneyFormatter $money;

    public function __construct(private readonly TranslatorInterface $translator, ?MoneyFormatter $money = null)
    {
        $this->money = $money ?? new MoneyFormatter($translator);
    }

    /** Builds the view of one comparison attempt. */
    public function present(ServiceComparisonReport $report): ServiceComparisonView
    {
        $priced = 0;
        foreach ($report->rows as $row) {
            $priced += $row->isPriced() ? 1 : 0;
        }
        $parameters = [
            '%service%' => $report->currentServiceCode,
            '%id%' => $report->correlationId,
            '%count%' => (string) $priced,
            '%rejected%' => (string) $report->rejected,
        ];

        [$type, $message] = match ($report->outcome) {
            ServiceComparisonOutcome::Compared => ['info', $this->translator->trans(self::KEY . 'outcome.compared', $parameters)],
            ServiceComparisonOutcome::NoValuation => ['warning', $this->translator->trans(self::KEY . 'outcome.no_valuation', $parameters)],
            ServiceComparisonOutcome::NoCandidates => ['warning', $this->translator->trans(self::KEY . 'outcome.no_candidates', $parameters)],
            ServiceComparisonOutcome::NotComparable => ['warning', $this->translator->trans(self::KEY . 'outcome.not_comparable', $parameters)],
            ServiceComparisonOutcome::Failed => ['error', $this->failure($report, $parameters)],
        };

        $labels = ServiceNameLabels::forList(array_map(
            static fn (ServiceComparisonRow $row): array => [$row->serviceCode, $row->serviceName],
            $report->rows,
        ));

        $notes = [];
        if ($report->rejected > 0) {
            $notes[] = $this->translator->trans(self::KEY . 'incomplete', $parameters);
        }
        if ($report->simulated) {
            $notes[] = $this->translator->trans('polkurier_sylius.shipment_draft.quote.simulated', $parameters, self::FLASHES);
        }

        return new ServiceComparisonView(
            new ActionResult($type, $message),
            $notes,
            array_map(fn (ServiceComparisonRow $row): ServiceComparisonRowView => $this->row($row, $labels->showsCode($row->serviceCode, $row->serviceName)), $report->rows),
        );
    }

    private function row(ServiceComparisonRow $row, bool $codeShown): ServiceComparisonRowView
    {
        $priced = $row->isPriced();

        return new ServiceComparisonRowView(
            $row->serviceCode,
            $row->serviceName,
            $row->pointService,
            $row->state->value,
            $priced && null !== $row->netPriceMinor ? $this->money->format($row->netPriceMinor) : null,
            $priced && null !== $row->grossPriceMinor ? $this->money->format($row->grossPriceMinor) : null,
            $row->unavailableReason,
            $row->current,
            $row->default,
            $priced && !$row->current,
            $codeShown,
        );
    }

    /** @param array<string, string> $parameters */
    private function failure(ServiceComparisonReport $report, array $parameters): string
    {
        $key = null !== $report->configurationProblem
            ? $report->configurationProblem->translationKey()
            : ($report->errorCategory?->translationKey() ?? 'polkurier_sylius.api_error.unknown');

        return $this->translator->trans($key) . ' ' . $this->translator->trans('polkurier_sylius.shipment_draft.quote.correlation', $parameters, self::FLASHES);
    }
}
