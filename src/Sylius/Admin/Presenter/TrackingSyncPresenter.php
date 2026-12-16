<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Tracking\TrackingSyncOutcome;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingSyncReport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "save waybill in Sylius" synchronisation from its report (R6 S4,
 * ADR-0013, decisions F5 and F12).
 *
 * Two entry points: present() always gives a message, for the manual button where the admin expects an
 * answer; attention() gives one only for outcomes that need the admin's eye (another number kept, shipment
 * busy, write failed), so a create or a reconciliation is not buried under a routine "number saved" note.
 * Success outcomes are green, a later order of a shipment with several live orders (ADR-0024 H10) is a note, harmless
 * refusals are warnings, a failed or busy write is an error; every warning and error ends with the correlation id that
 * leads to the log entries. The text
 * already stored in Sylius is never quoted: it is free text typed by the shop.
 *
 * @internal
 */
final class TrackingSyncPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_tracking.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for any outcome of one synchronisation.
     *
     * @param TrackingSyncReport $report what SyncShipmentTracking ended with
     */
    public function present(TrackingSyncReport $report): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId];
        if (null !== $report->waybill) {
            $parameters['%waybill%'] = $report->waybill;
        }

        $type = match ($report->outcome) {
            TrackingSyncOutcome::Written, TrackingSyncOutcome::AlreadySet => 'success',
            TrackingSyncOutcome::Failed, TrackingSyncOutcome::Busy => 'error',
            TrackingSyncOutcome::Secondary, TrackingSyncOutcome::Replaced => 'info',
            default => 'warning',
        };
        $message = $this->translator->trans(self::KEY . $report->outcome->value, $parameters, self::DOMAIN);
        if ('success' !== $type && 'info' !== $type) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN);
        }

        return new ActionResult($type, $message);
    }

    /**
     * Message only when the outcome needs the admin's attention or replaced a stale waybill, null otherwise.
     *
     * @param TrackingSyncReport $report what SyncShipmentTracking ended with after a create or a reconciliation
     */
    public function attention(TrackingSyncReport $report): ?ActionResult
    {
        return $report->outcome->isAnnounced() ? $this->present($report) : null;
    }
}
