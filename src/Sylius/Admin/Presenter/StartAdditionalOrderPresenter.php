<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Submission\StartAdditionalOrderReport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "additional parcel" admin action from its report (ADR-0024 S3).
 *
 * Follows ReleaseShipmentPresenter: a started additional parcel is a success that names the order that stays live and
 * reminds what the new draft does not inherit (parcels, cash on delivery, insurance); a refusal says why and ends with
 * the correlation id that leads to the log entries. Only codes and the Polkurier order number are used, never API
 * texts or recipient data.
 *
 * @internal
 */
final class StartAdditionalOrderPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_additional.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for one "additional parcel" action.
     *
     * @param StartAdditionalOrderReport $report what StartAdditionalOrder ended with
     */
    public function present(StartAdditionalOrderReport $report): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId, '%number%' => $report->orderNumber ?? ''];

        if ($report->isStarted()) {
            return new ActionResult('success', $this->translator->trans(self::KEY . 'started', $parameters, self::DOMAIN));
        }

        $message = $this->translator->trans(self::KEY . 'refused.' . ($report->refusal?->value ?? 'conflict'), $parameters, self::DOMAIN);

        return new ActionResult('error', $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }
}
