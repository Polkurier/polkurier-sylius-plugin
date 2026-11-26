<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Carrier\CarrierCatalogRefreshReport;
use Polkurier\SyliusPlugin\Application\Connection\ConnectionTestReport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the message of the "test connection" and "fetch services" admin actions from their reports
 * (ADR-0010, decision 4). Shared by the POST controllers (flash after redirect) and the live cards
 * (inline message), so both paths tell the administrator exactly the same thing: the outcome, the
 * correlation id on failure and a clear note when the mock transport only simulated the answer.
 *
 * @internal
 */
final class ProfileActionResultPresenter
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /** Message of a connection test; an error with the correlation id when the test failed. */
    public function connectionTest(ConnectionTestReport $report): ActionResult
    {
        $parameters = $this->parameters($report->environment->value, $report->correlationId);
        $message = $this->translator->trans('polkurier_sylius.connection_test.result', $parameters + [
            '%message%' => $this->translator->trans($report->translationKey()),
        ]);
        if (!$report->isSuccessful()) {
            $message .= ' ' . $this->translator->trans('polkurier_sylius.connection_test.correlation', $parameters);
        }

        return new ActionResult(match (true) {
            !$report->isSuccessful() => 'error',
            $report->simulated => 'info',
            default => 'success',
        }, $message);
    }

    /**
     * Message of a service list refresh: the number of services, a warning when an empty answer was
     * ignored or entries were dropped, the correlation id on failure.
     */
    public function carrierCatalog(CarrierCatalogRefreshReport $report): ActionResult
    {
        $parameters = $this->parameters($report->environment->value, $report->correlationId) + [
            '%count%' => $report->carrierCount,
            '%rejected%' => $report->rejectedEntries,
        ];
        $message = $this->translator->trans('polkurier_sylius.carrier_catalog.result', $parameters + [
            '%message%' => $this->translator->trans($report->translationKey(), $parameters),
        ]);
        if ($report->rejectedEntries > 0) {
            $message .= ' ' . $this->translator->trans('polkurier_sylius.carrier_catalog.rejected_entries', $parameters);
        }
        if (!$report->isSuccessful()) {
            $message .= ' ' . $this->translator->trans('polkurier_sylius.connection_test.correlation', $parameters);
        }

        return new ActionResult(match (true) {
            !$report->isSuccessful() => 'error',
            $report->emptyListIgnored, $report->rejectedEntries > 0 => 'warning',
            $report->simulated => 'info',
            default => 'success',
        }, $message);
    }

    /** @return array<string, string> */
    private function parameters(string $environment, string $correlationId): array
    {
        return [
            '%environment%' => $this->translator->trans('polkurier_sylius.ui.environment.' . $environment),
            '%correlation_id%' => $correlationId,
        ];
    }
}
