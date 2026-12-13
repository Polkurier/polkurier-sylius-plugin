<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;
use Polkurier\SyliusPlugin\Application\Bulk\BulkRowOutcome;
use Polkurier\SyliusPlugin\Application\Submission\CreateOrderHint;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentOutcome;
use Polkurier\SyliusPlugin\Application\Submission\UnknownOutcomeKind;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkRunResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkRunResultRow;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translated messages of the result panel of the bulk shipping page (ADR-0028 K4, K10, K11).
 *
 * Works from the stored codes only (BulkRunResultRow), never from API texts or recipient data. Reuses the flash
 * messages of the single create action (CreateShipmentPresenter's `polkurier_sylius.shipment_create.*` keys) for the
 * CreateShipment refusals and failures, so the same cause reads the same in both flows, and adds the bulk-only cases
 * (not started, channel or cash on delivery benched, draft not built, row not selectable) and the stop reasons.
 * A recognised refusal reason code (ADR-0029) is shown translated; the API's own text is not part of the stored row.
 * An uncertain row of CARRIER_ERROR or ORDER_OUTCOME_UNKNOWN (ADR-0029, K4) has its own text, and for CARRIER_ERROR the
 * hint asks for a check with the carrier instead of a reconciliation, which cannot find it.
 *
 * @internal
 */
final class BulkCreatePresenter
{
    private const FLASHES = 'flashes';

    private const CREATE = 'polkurier_sylius.shipment_create.';

    private const KEY = 'polkurier_sylius.ui.bulk_shipments.result.';

    /** Bank-account refusals of API 1.18.0 with a message of their own in the single flow. */
    private const BANK_ACCOUNT_REFUSALS = [
        'BANK_ACCOUNT_NOT_VERIFIED' => 'rejected_bank_account_not_verified',
        'BANK_ACCOUNT_REQUIRED' => 'rejected_bank_account_required',
    ];

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and alert type of one row of the last run.
     *
     * @param BulkRunResultRow $row stored row
     */
    public function row(BulkRunResultRow $row): ActionResult
    {
        $outcome = BulkRowOutcome::tryFrom($row->outcome);
        [$type, $message] = match ($outcome) {
            BulkRowOutcome::Created => $row->unsaved
                ? ['warning', $this->trans('created') . ' ' . $this->trans('unsaved')]
                : ['success', $this->trans('created')],
            BulkRowOutcome::Unknown => ['warning', $this->unknown($row)],
            BulkRowOutcome::NotStarted => ['info', $this->trans('not_started')],
            BulkRowOutcome::ChannelBenched => ['warning', $this->trans('channel_benched')],
            BulkRowOutcome::CodBenched => ['warning', $this->trans('cod_benched')],
            BulkRowOutcome::ServiceBenched => ['warning', $this->trans('service_benched')],
            default => ['error', $this->skipped($row)],
        };

        $hint = null === $row->hint ? null : CreateOrderHint::tryFrom($row->hint);
        if (null !== $hint) {
            $message .= ' ' . $this->translator->trans($hint->translationKey(), [], self::FLASHES);
        }

        $k4 = BulkRowOutcome::Unknown === $outcome && UnknownOutcomeKind::Reconcilable !== $this->kind($row);
        if (!$k4 && null !== $row->category && null !== ($category = ApiErrorCategory::tryFrom($row->category))) {
            $message .= ' ' . $this->translator->trans($category->translationKey());
        }
        if ($row->simulated) {
            $message .= ' ' . $this->translator->trans(self::CREATE . 'simulated', [], self::FLASHES);
        }
        if (null !== $row->correlationId) {
            $message .= ' ' . $this->translator->trans(self::CREATE . 'correlation', ['%id%' => $row->correlationId], self::FLASHES);
        }

        return new ActionResult($type, $message);
    }

    /**
     * Why the run stopped before its last row, or null when every row got its turn.
     *
     * @param BulkRunResult $result stored run
     */
    public function stop(BulkRunResult $result): ?ActionResult
    {
        if (null === $result->stop) {
            return null;
        }

        return new ActionResult(
            'time_budget' === $result->stop ? 'info' : 'warning',
            $this->translator->trans('polkurier_sylius.ui.bulk_shipments.stop.' . $result->stop) . ' '
            . $this->translator->trans(self::CREATE . 'correlation', ['%id%' => $result->correlationId], self::FLASHES),
        );
    }

    /** The uncertain-row text: K4 codes have their own message and, for CARRIER_ERROR, a carrier check instead of reconcile. */
    private function unknown(BulkRunResultRow $row): string
    {
        [$key, $hint] = match ($this->kind($row)) {
            UnknownOutcomeKind::CarrierUnverified => ['unknown_carrier', 'carrier_check'],
            UnknownOutcomeKind::OutcomeUnknown => ['unknown_outcome', 'reconcile'],
            UnknownOutcomeKind::Reconcilable => ['unknown', 'reconcile'],
        };

        return $this->translator->trans(self::CREATE . $key, [], self::FLASHES) . ' ' . $this->trans($hint);
    }

    private function kind(BulkRunResultRow $row): UnknownOutcomeKind
    {
        return match ($row->apiCode) {
            UnknownOutcomeKind::CARRIER_ERROR_CODE => UnknownOutcomeKind::CarrierUnverified,
            UnknownOutcomeKind::ORDER_OUTCOME_UNKNOWN_CODE => UnknownOutcomeKind::OutcomeUnknown,
            default => UnknownOutcomeKind::Reconcilable,
        };
    }

    private function skipped(BulkRunResultRow $row): string
    {
        if (BulkRunResultRow::REFUSAL_NOT_SELECTABLE === $row->refusal) {
            return $this->trans('not_selectable');
        }
        if (null !== $row->refusal) {
            return $this->translator->trans(self::CREATE . 'refused.' . $row->refusal, [], self::FLASHES);
        }

        $reason = null === $row->reason ? null : RefusalReason::tryFrom($row->reason);

        return match ($row->createOutcome) {
            CreateShipmentOutcome::NotSent->value => $this->translator->trans(self::CREATE . 'not_sent', [], self::FLASHES),
            CreateShipmentOutcome::Rejected->value => null !== $reason
                ? $this->translator->trans($reason->translationKey())
                : $this->translator->trans(self::CREATE . (self::BANK_ACCOUNT_REFUSALS[$row->apiCode ?? ''] ?? 'rejected'), [], self::FLASHES),
            default => $this->trans('draft_failed'),
        };
    }

    private function trans(string $key): string
    {
        return $this->translator->trans(self::KEY . $key);
    }
}
