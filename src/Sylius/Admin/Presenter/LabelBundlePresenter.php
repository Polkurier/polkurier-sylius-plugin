<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Label\FetchLabelBundleReport;
use Polkurier\SyliusPlugin\Application\Label\LabelBundleOutcome;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of a combined label request that handed out no file (ADR-0028 K14, invariant 5).
 *
 * Follows LabelFetchPresenter: the outcome decides the type, a failed call adds the failure category (and the wait of
 * a 429), the simulated note and the correlation id close the message. Refusals name the Sylius orders at fault by
 * their order numbers, which the caller resolves from the shipment ids; API texts never reach the admin.
 *
 * @internal
 */
final class LabelBundlePresenter
{
    private const FLASHES = 'flashes';

    private const LABEL = 'polkurier_sylius.shipment_label.';

    private const KEY = 'polkurier_sylius.ui.bulk_shipments.labels.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for a combined label request without a file.
     *
     * @param FetchLabelBundleReport $report       what FetchLabelBundle ended with
     * @param array<int, string>     $orderNumbers Sylius order number per shipment id, to name the orders at fault
     *
     * @throws \InvalidArgumentException for a fetched bundle, which is answered with the file instead
     */
    public function present(FetchLabelBundleReport $report, array $orderNumbers = []): ActionResult
    {
        if (LabelBundleOutcome::Fetched === $report->outcome) {
            throw new \InvalidArgumentException('A fetched bundle is answered with the file, not with a flash message.');
        }

        $orders = implode(', ', array_map(
            static fn (int $shipmentId): string => '' !== ($orderNumbers[$shipmentId] ?? '') ? '#' . $orderNumbers[$shipmentId] : '#' . $shipmentId,
            $report->refusedShipmentIds,
        ));
        $message = match ($report->outcome) {
            LabelBundleOutcome::Unavailable => $this->translator->trans(self::KEY . 'unavailable'),
            LabelBundleOutcome::UnsupportedFormat => $this->translator->trans(self::LABEL . 'unsupported_format', [], self::FLASHES),
            LabelBundleOutcome::Failed => $this->translator->trans(self::KEY . 'failed'),
            default => $this->translator->trans(self::KEY . 'refused.' . ($report->refusal->value ?? 'empty')),
        };
        if ('' !== $orders) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'orders', ['%orders%' => $orders]);
        }

        if (null !== $report->failure && LabelBundleOutcome::Failed === $report->outcome) {
            $message .= ' ' . $this->translator->trans($report->failure->category->translationKey());
            if (ApiErrorCategory::RateLimited === $report->failure->category && null !== $report->retryAfterSeconds) {
                $message .= ' ' . $this->translator->trans(self::LABEL . 'retry_after', ['%seconds%' => $report->retryAfterSeconds], self::FLASHES);
            }
        }
        if ($report->simulated) {
            $message .= ' ' . $this->translator->trans(self::LABEL . 'simulated', [], self::FLASHES);
        }

        $type = \in_array($report->outcome, [LabelBundleOutcome::Unavailable, LabelBundleOutcome::Refused], true) ? 'warning' : 'error';

        return new ActionResult($type, $message . ' ' . $this->translator->trans(self::LABEL . 'correlation', ['%id%' => $report->correlationId], self::FLASHES));
    }
}
