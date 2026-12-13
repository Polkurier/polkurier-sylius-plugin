<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\StatusEmail\DueStatusEmail;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailDelivery;

/**
 * Port of the e-mail to the customer about a Polkurier status (ADR-0027 K12, K13).
 *
 * Application layer. The Sylius adapter loads the order, takes its customer's e-mail address and sends the
 * `polkurier_shipment_status` e-mail through the Sylius mailer, so a shop can disable, re-route or re-template it like any
 * Sylius e-mail. The address never leaves the adapter.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface CustomerStatusMailer
{
    /**
     * Whether the shop has the e-mail enabled in `sylius_mailer`. When it has not, the run claims nothing, so turning the
     * e-mail back on later does not find pairs already marked as sent.
     */
    public function isEnabled(): bool;

    /**
     * Sends the e-mail of one due entry to the customer of its order.
     *
     * @param DueStatusEmail $due the claimed e-mail
     *
     * @return StatusEmailDelivery Sent, or why nothing could be sent
     *
     * @throws \Throwable when the mailer or the template fails; the caller records a failed attempt
     */
    public function send(DueStatusEmail $due): StatusEmailDelivery;
}
