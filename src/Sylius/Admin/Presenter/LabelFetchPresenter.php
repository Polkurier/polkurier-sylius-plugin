<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Label\LabelFetchOutcome;
use Polkurier\SyliusPlugin\Application\Label\LabelFetchReport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "download the label" action when no file is handed out (R7, ADR-0015 Q4).
 *
 * A fetched label is answered with the PDF itself, so it never reaches this presenter. Every other outcome is an
 * error, except a label Polkurier does not have yet (or no longer has), which is a warning. A failure ends with its
 * category, a 429 with the wait it asked for, and every message with the correlation id; a note says when the mock
 * transport only simulated the answer. Only codes and the order number are used: API texts never reach the admin.
 *
 * @internal
 */
final class LabelFetchPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_label.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for a label request that handed out no file.
     *
     * @param LabelFetchReport $report what FetchLabel ended with
     *
     * @throws \InvalidArgumentException for a fetched label, which is answered with the file instead
     */
    public function present(LabelFetchReport $report): ActionResult
    {
        if (LabelFetchOutcome::Fetched === $report->outcome) {
            throw new \InvalidArgumentException('A fetched label is answered with the file, not with a flash message.');
        }

        $parameters = ['%id%' => $report->correlationId, '%number%' => $report->orderNumber ?? ''];
        $message = match ($report->outcome) {
            LabelFetchOutcome::Unavailable => $this->translator->trans(self::KEY . 'unavailable', $parameters, self::DOMAIN),
            LabelFetchOutcome::UnsupportedFormat => $this->translator->trans(self::KEY . 'unsupported_format', $parameters, self::DOMAIN),
            LabelFetchOutcome::Failed => $this->translator->trans(self::KEY . 'failed', $parameters, self::DOMAIN),
            default => $this->translator->trans(self::KEY . 'refused.' . ($report->refusal?->value ?? 'unknown'), $parameters, self::DOMAIN),
        };

        if (null !== $report->failure && LabelFetchOutcome::Failed === $report->outcome) {
            $message .= ' ' . $this->translator->trans($report->failure->category->translationKey());
            if (ApiErrorCategory::RateLimited === $report->failure->category && null !== $report->retryAfterSeconds) {
                $message .= ' ' . $this->translator->trans(self::KEY . 'retry_after', ['%seconds%' => $report->retryAfterSeconds], self::DOMAIN);
            }
        }
        if ($report->simulated) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
        }

        $type = LabelFetchOutcome::Unavailable === $report->outcome ? 'warning' : 'error';

        return new ActionResult($type, $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }
}
