<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Submission\ReleaseBasis;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseOutcome;
use Polkurier\SyliusPlugin\Application\Submission\ReleaseReport;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "release the shipment" admin action from its report (R6 S3, ADR-0013).
 *
 * Follows CreateShipmentPresenter: the outcome decides the flash type, a refusal says why and ends with
 * the correlation id that leads to the log entries. A release is a success; a release on the admin's
 * own declaration is shown as a warning so it is not mistaken for a verified one; a release after CARRIER_ERROR /
 * ORDER_OUTCOME_UNKNOWN (ADR-0029, K4) has its own wording, because the declaration concerns the carrier. Only codes and the
 * Sylius order number are used, never the API's texts or the recipient's data.
 *
 * @internal
 */
final class ReleaseShipmentPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_release.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for one release.
     *
     * @param ReleaseReport $report      what ReleaseShipment ended with
     * @param string        $orderNumber Sylius order number, named in the success message
     */
    public function present(ReleaseReport $report, string $orderNumber): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId, '%order%' => $orderNumber];

        if (ReleaseOutcome::Released === $report->outcome) {
            $declared = ReleaseBasis::Declared === $report->basis;
            $key = match (true) {
                !$declared => 'released.verified',
                $report->kind->notFoundVerifies() => 'released.declared',
                default => 'released.carrier_declared',
            };

            return new ActionResult($declared ? 'warning' : 'success', $this->translator->trans(self::KEY . $key, $parameters, self::DOMAIN));
        }

        $message = $this->translator->trans(self::KEY . 'refused.' . ($report->refusal?->value ?? 'unknown'), $parameters, self::DOMAIN);

        return new ActionResult('error', $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }
}
