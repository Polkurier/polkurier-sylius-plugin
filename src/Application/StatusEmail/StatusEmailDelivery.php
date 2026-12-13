<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\StatusEmail;

/**
 * What the mailer adapter did with one due e-mail (ADR-0027). A failure of the mailer or the template is not a case: it is
 * thrown, so the use case records it as Failed and retries it.
 *
 * @internal
 */
enum StatusEmailDelivery: string
{
    case Sent = 'sent';

    /** The Sylius order has no customer or the customer has no e-mail address. */
    case NoRecipient = 'no_recipient';

    /** The Sylius order no longer exists. */
    case OrderGone = 'order_gone';
}
