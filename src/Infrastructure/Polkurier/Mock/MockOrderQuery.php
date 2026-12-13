<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\Query\OrderLookupCriteria;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrder;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrders;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionIdentity;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * `get_orders` of the default `mock` transport: answers from the `[mock:*]` markers of the attempt's description.
 *
 * Counterpart of MockOrderSubmission for the reconciliation of an unknown outcome (E12). Markers are matched
 * case-insensitively in the frozen description carried by the criteria:
 *
 *  - `[mock:lost]`  - one active order, with the number MockOrderSubmission would have created;
 *  - `[mock:twins]` - two distinct active orders;
 *  - `[mock:void]`  - one cancelled order;
 *  - anything else (including `[mock:unknown]` and the K4 markers `[mock:carrier-error]`, `[mock:outcome-unknown]`) - nothing found.
 *
 * The cancel markers of MockOrderCancellation take precedence over the ones above (combining them is
 * unsupported): `[mock:cancel-lost]` - the order, cancelled (status `A`); `[mock:cancel-refused]` - the order,
 * still active; `[mock:cancel-gone]` - nothing found; `[mock:cancel-not-sent]` - as without a marker.
 *
 * Status sync (R8, ADR-0016) passes the number of the order it refreshes (`expectedOrderNumber`). When no
 * marker above decides, the answer is that order, with the status chosen by `[mock:status-<CODE>]` (any code
 * of PolkurierOrderStatus, e.g. `[mock:status-wp]`, `[mock:status-d]`) or `P` without one;
 * `[mock:status-unknown]` answers a code the plugin does not know (UNKNOWN_CODE) and `[mock:status-gone]`
 * nothing. The status date is the lookup's lower bound plus STATUS_DATE_OFFSET, a delivered order is
 * delivered at that moment too.
 *
 * Deterministic, no network traffic, every order flagged `simulated`, statuses are real Polkurier codes
 * (`P` active, `A` cancelled), no service code (so never a mismatch). Infrastructure adapter of the
 * OrderQuery port; collaborates with the reconcile, cancellation check and status sync use cases.
 *
 * @internal
 */
final class MockOrderQuery implements OrderQuery
{
    /** Prefix of the status markers; the code follows, e.g. `[mock:status-oc]`. */
    public const MARKER_STATUS_PREFIX = '[mock:status-';

    public const MARKER_STATUS_UNKNOWN = '[mock:status-unknown]';

    public const MARKER_STATUS_GONE = '[mock:status-gone]';

    /** Raw code answered for `[mock:status-unknown]`: well-formed, but not a status the plugin knows. */
    public const UNKNOWN_CODE = 'XQ';

    /** Status (and delivery) date: the lookup's lower bound plus this. */
    public const STATUS_DATE_OFFSET = '+1 day';

    public function findByExternalIds(ApiProfile $profile, OrderLookupCriteria $criteria, string $correlationId): FoundOrders
    {
        $description = strtolower($criteria->description);
        $identity = $criteria->identity;

        if (str_contains($description, MockOrderCancellation::MARKER_CANCEL_LOST)) {
            return new FoundOrders([self::order($identity, true, 1, 'A')]);
        }
        if (str_contains($description, MockOrderCancellation::MARKER_CANCEL_REFUSED)) {
            return new FoundOrders([self::order($identity, false, 1, 'O')]);
        }
        if (str_contains($description, MockOrderCancellation::MARKER_CANCEL_GONE) || str_contains($description, MockOrderCancellation::MARKER_CANCEL_NOT_SENT)) {
            return new FoundOrders([]);
        }
        if (str_contains($description, MockOrderSubmission::MARKER_TWINS)) {
            return new FoundOrders([
                self::order($identity, false, 1),
                self::order($identity, false, 2),
            ]);
        }
        if (str_contains($description, MockOrderSubmission::MARKER_LOST)) {
            return new FoundOrders([self::order($identity, false, 1)]);
        }
        if (str_contains($description, MockOrderSubmission::MARKER_VOID)) {
            return new FoundOrders([self::order($identity, true, 1)]);
        }
        if (null !== $criteria->expectedOrderNumber) {
            return self::statusOf($criteria, $description);
        }

        return new FoundOrders([]);
    }

    /** The order status sync asked for, with the status of its marker. */
    private static function statusOf(OrderLookupCriteria $criteria, string $description): FoundOrders
    {
        if (str_contains($description, self::MARKER_STATUS_GONE)) {
            return new FoundOrders([]);
        }
        $code = PolkurierOrderStatus::Confirmed->value;
        if (str_contains($description, self::MARKER_STATUS_UNKNOWN)) {
            $code = self::UNKNOWN_CODE;
        } elseif (1 === preg_match('/' . preg_quote(self::MARKER_STATUS_PREFIX, '/') . '([a-z]{1,2})\]/', $description, $match)) {
            $status = PolkurierOrderStatus::fromCode(strtoupper($match[1]));
            $code = PolkurierOrderStatus::Unknown === $status ? $code : $status->value;
        }
        $statusDate = $criteria->createdFrom->modify(self::STATUS_DATE_OFFSET);
        $cancelled = PolkurierOrderStatus::Cancelled->value === $code;

        return new FoundOrders([new FoundOrder(
            (string) $criteria->expectedOrderNumber,
            $cancelled,
            $code,
            [MockOrderSubmission::waybillFor($criteria->identity)],
            simulated: true,
            statusDate: $statusDate,
            deliveredAt: PolkurierOrderStatus::Delivered->value === $code ? $statusDate : null,
        )]);
    }

    private static function order(SubmissionIdentity $identity, bool $cancelled, int $position, ?string $statusCode = null): FoundOrder
    {
        return new FoundOrder(
            MockOrderSubmission::orderNumberFor($identity, $position),
            $cancelled,
            $statusCode ?? ($cancelled ? PolkurierOrderStatus::Cancelled->value : PolkurierOrderStatus::Confirmed->value),
            [MockOrderSubmission::waybillFor($identity, $position)],
            simulated: true,
        );
    }
}
