<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

/**
 * What a recognised Polkurier refusal is about: one order, the whole account, or one carrier service of the account.
 *
 * Carried by RefusalReason::scope() and read by the bulk run policy (ADR-0028 K10, ADR-0029 phase 2): an order-level
 * refusal leaves the run going, an account-level one benches every later row of the channel, and an account-and-carrier
 * one benches only the later rows of the channel that use the same service.
 *
 * @internal
 */
enum RefusalScope
{
    /** The refusal concerns this order's data only; other orders of the channel may pass. */
    case Order;

    /** The refusal concerns the merchant's Polkurier account; other orders of the channel will fail the same way. */
    case Account;

    /** The account cannot use the requested carrier service; orders for other services may pass. */
    case AccountCarrier;
}
