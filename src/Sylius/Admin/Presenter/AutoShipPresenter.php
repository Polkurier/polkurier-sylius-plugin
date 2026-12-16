<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\AutoShip\AutoShipOutcome;
use Polkurier\SyliusPlugin\Application\AutoShip\AutoShipReport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the automatic "ship" that follows an admin action (ADR-0034 S4).
 *
 * Sylius adapter next to TrackingSyncPresenter, used by the create, reconcile and status refresh actions after
 * ApplyShipRule::forShipment(). Only outcomes the admin should know about give a message: a shipment marked as shipped
 * (so a state change in Sylius never happens unseen, with or without the customer e-mail) is a note, a busy shipment is a
 * note too (the cron retries), a failure is a warning with the correlation id. A channel without a rule, a shipment that
 * is not due and a shipment Sylius refused (shipped or cancelled meanwhile) give none.
 *
 * @internal
 */
final class AutoShipPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_auto_ship.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type when the outcome needs the admin's eye, null otherwise.
     *
     * @param AutoShipReport $report what ApplyShipRule::forShipment() ended with
     *
     * @return ActionResult|null the flash to add, or null for NotDue and Refused
     */
    public function attention(AutoShipReport $report): ?ActionResult
    {
        $parameters = ['%id%' => $report->correlationId];

        return match ($report->outcome) {
            AutoShipOutcome::Shipped => new ActionResult('info', $this->translator->trans(self::KEY . ($report->emailSent ? 'shipped_email' : 'shipped'), [], self::DOMAIN)),
            AutoShipOutcome::Busy => new ActionResult('info', $this->translator->trans(self::KEY . 'busy', [], self::DOMAIN)),
            AutoShipOutcome::Failed => new ActionResult(
                'warning',
                $this->translator->trans(self::KEY . 'failed', [], self::DOMAIN) . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN),
            ),
            AutoShipOutcome::NotDue, AutoShipOutcome::Refused => null,
        };
    }
}
