<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

/**
 * What the shipment draft page shows after the "compare prices of all services" action: a status alert, extra
 * notes (simulated transport, incomplete list) and the table rows. Built by ServiceComparisonPresenter from the
 * report of CompareDraftServices and handed to the page template as `service_comparison`.
 *
 * @internal
 */
final class ServiceComparisonView
{
    /**
     * @param list<string>                   $notes notes shown under the alert (translated, plain text)
     * @param list<ServiceComparisonRowView> $rows rows in display order
     */
    public function __construct(
        public readonly ActionResult $alert,
        public readonly array $notes,
        public readonly array $rows,
    ) {
    }
}
