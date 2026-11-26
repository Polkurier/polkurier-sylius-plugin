<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

/**
 * One row of the service price comparison table on the shipment draft page, ready for Twig: prices are already
 * formatted, texts are plain (Twig escapes them). Built by ServiceComparisonPresenter; holds no personal data.
 *
 * @internal
 */
final class ServiceComparisonRowView
{
    /**
     * @param string      $state       "priced", "unavailable" or "not_quoted"
     * @param string|null $net         formatted net price, null when the service was not priced
     * @param string|null $gross       formatted gross price, null when the service was not priced
     * @param string|null $reason      the API's unavailability reason, plain text
     * @param bool        $pickable    whether the "Wybierz" (pick) button is offered: priced and not the current service
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly bool $pointService,
        public readonly string $state,
        public readonly ?string $net,
        public readonly ?string $gross,
        public readonly ?string $reason,
        public readonly bool $current,
        public readonly bool $default,
        public readonly bool $pickable,
        public readonly bool $codeShown = false,
    ) {
    }
}
