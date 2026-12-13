<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig function of the admin order page that exposes the submission of a shipment to Polkurier (R6).
 * The work is done lazily by ShipmentSubmissionRuntime, so registering the extension costs nothing on
 * the pages that never call it.
 *
 * @internal
 */
final class ShipmentSubmissionExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_shipment_submission', [ShipmentSubmissionRuntime::class, 'submissionOf']),
            new TwigFunction('polkurier_sylius_shipment_submission_blocked', [ShipmentSubmissionRuntime::class, 'isBlocked']),
            new TwigFunction('polkurier_sylius_shipment_detached_orders', [ShipmentSubmissionRuntime::class, 'detachedOrdersOf']),
            new TwigFunction('polkurier_sylius_status_emails', [ShipmentSubmissionRuntime::class, 'statusEmailsOf']),
        ];
    }
}
