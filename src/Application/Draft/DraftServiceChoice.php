<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * One Polkurier service the admin may choose on a shipment draft (ADR-0014 W6-D5), as listed by OfferedDraftServices.
 *
 * Application layer value object read by the draft form (the choice list is the only whitelist of the submitted code)
 * and the draft page. The name comes from the untrusted carrier list and is shown escaped, never translated.
 *
 * @internal
 */
final class DraftServiceChoice
{
    /**
     * @param string $code         Polkurier service code (Carrier::CODE_PATTERN)
     * @param string $name         display name from the active account's carrier list; the code when the list lacks it
     * @param bool   $pointService whether the service delivers to a recipient pickup point
     * @param bool   $available    whether the active account's stored carrier list offers the service; false only for the
     *                             draft's current or default service kept on the list although the account lacks it (W6-D3)
     * @param bool   $default      whether it is the shipping method mapping's service (W6-D2)
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly bool $pointService,
        public readonly bool $available = true,
        public readonly bool $default = false,
    ) {
    }
}
