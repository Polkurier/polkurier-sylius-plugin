<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;

/**
 * What one row of `polkurier_shipment_attempt` records (R6, ADR-0013 S3).
 *
 * Three API operations (the `create_order` attempt itself, every `get_orders` check of it and, since R6b, every
 * `cancel_order` attempt of the created order) and two manual decisions that call no API but must keep who made
 * them and on what basis: the release of an unknown attempt (D16, D17) and the resolution of an unknown
 * cancellation (R6b, G7). Since R7 also every `get_label` call of a created order (ADR-0015 Q6), as an audit of who
 * fetched the recipient's data; nothing reads these rows for state. Since R8 every manual status refresh of a
 * created order (`status_sync`, a `get_orders` call; ADR-0016 Q6); the automatic checks write no row. Since W3 of
 * ADR-0021 every `save_bank_account` call of the payout account verification started from the shipment draft
 * (`verify_bank_account`), as the audit of who submitted the ownership statement. The stored strings of the API
 * operations other than `status_sync` and `verify_bank_account` equal ApiOperation values. Since ADR-0024 also the
 * admin's detach of a created order from the shipment's slot before an additional order (`detach`, no API call), as
 * the audit of who started the additional order.
 *
 * @internal
 */
enum AttemptOperation: string
{
    case CreateOrder = 'create_order';
    case GetOrders = 'get_orders';
    case Release = 'release';
    case CancelOrder = 'cancel_order';
    case Resolve = 'resolve';
    case GetLabel = 'get_label';
    case StatusSync = 'status_sync';
    case VerifyBankAccount = 'verify_bank_account';
    case Detach = 'detach';

    /** The API operation behind the row, or null for a manual decision. */
    public function apiOperation(): ?ApiOperation
    {
        return match ($this) {
            self::CreateOrder => ApiOperation::CreateOrder,
            self::GetOrders, self::StatusSync => ApiOperation::GetOrders,
            self::CancelOrder => ApiOperation::CancelOrder,
            self::GetLabel => ApiOperation::GetLabel,
            self::VerifyBankAccount => ApiOperation::SaveBankAccount,
            self::Release, self::Resolve, self::Detach => null,
        };
    }
}
