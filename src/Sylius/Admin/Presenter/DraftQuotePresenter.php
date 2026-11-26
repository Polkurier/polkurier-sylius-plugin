<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Draft\DraftQuoteOutcome;
use Polkurier\SyliusPlugin\Application\Draft\DraftQuoteReport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "quote" action on a shipment draft from its report (ADR-0011,
 * decision 5). Follows ProfileActionResultPresenter: the outcome, the correlation id on failure and a
 * clear note when the mock transport only simulated the answer. Prices are formatted for the admin
 * locale. The API's own unavailability reason is never echoed, only the service code of the draft.
 *
 * @internal
 */
final class DraftQuotePresenter
{
    private const DOMAIN = 'flashes';

    private readonly MoneyFormatter $money;

    public function __construct(private readonly TranslatorInterface $translator, ?MoneyFormatter $money = null)
    {
        $this->money = $money ?? new MoneyFormatter($translator);
    }

    /** Message and flash type for the outcome of one quote attempt. */
    public function present(DraftQuoteReport $report): ActionResult
    {
        $parameters = ['%service%' => $report->serviceCode, '%id%' => $report->correlationId];

        [$type, $message] = match ($report->outcome) {
            DraftQuoteOutcome::Priced => ['success', $this->translator->trans('polkurier_sylius.shipment_draft.quote.priced', $parameters + [
                '%gross%' => $this->money->format($report->valuation?->grossPriceMinor ?? 0),
                '%net%' => $this->money->format($report->valuation?->netPriceMinor ?? 0),
            ], self::DOMAIN)],
            DraftQuoteOutcome::CannotCarry => ['warning', $this->translator->trans('polkurier_sylius.shipment_draft.quote.cannot_carry', $parameters, self::DOMAIN)],
            DraftQuoteOutcome::Unavailable => ['warning', $this->translator->trans('polkurier_sylius.shipment_draft.quote.unavailable', $parameters, self::DOMAIN)],
            DraftQuoteOutcome::NoValuation => ['warning', $this->translator->trans('polkurier_sylius.shipment_draft.quote.no_valuation', $parameters, self::DOMAIN)],
            DraftQuoteOutcome::NotSendable => ['error', $this->translator->trans('polkurier_sylius.shipment_draft.quote.not_sendable', $parameters, self::DOMAIN)],
            DraftQuoteOutcome::Failed => ['error', $this->failure($report, $parameters)],
        };

        if ($report->isSimulated()) {
            $message .= ' ' . $this->translator->trans('polkurier_sylius.shipment_draft.quote.simulated', $parameters, self::DOMAIN);
        }

        return new ActionResult($type, $message);
    }

    /** @param array<string, string> $parameters */
    private function failure(DraftQuoteReport $report, array $parameters): string
    {
        $key = null !== $report->configurationProblem
            ? $report->configurationProblem->translationKey()
            : ($report->errorCategory?->translationKey() ?? 'polkurier_sylius.api_error.unknown');

        return $this->translator->trans($key) . ' ' . $this->translator->trans('polkurier_sylius.shipment_draft.quote.correlation', $parameters, self::DOMAIN);
    }
}
