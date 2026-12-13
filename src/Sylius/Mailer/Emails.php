<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Mailer;

/**
 * Codes of the e-mails the plugin registers in the Sylius mailer (`sylius_mailer.emails`, ADR-0027 K12).
 *
 * The code is the key a shop uses in its own `sylius_mailer` configuration to disable the e-mail, change its template or
 * its sender. Registered by PolkurierSyliusExtension::prepend() and sent by SyliusCustomerStatusMailer.
 *
 * @internal
 */
final class Emails
{
    /** E-mail to the customer about the Polkurier status of a shipment (in transit, delivered, problem, returned). */
    public const STATUS = 'polkurier_shipment_status';

    /** Template of the status e-mail; a shop overrides it in `templates/bundles/PolkurierSyliusPlugin/shop/email/`. */
    public const STATUS_TEMPLATE = '@PolkurierSyliusPlugin/shop/email/shipment_status.html.twig';

    private function __construct()
    {
    }
}
