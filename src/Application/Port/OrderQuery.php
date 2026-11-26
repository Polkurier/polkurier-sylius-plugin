<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Query\OrderLookupCriteria;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrders;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Read port of `get_orders` used to reconcile a `create_order` attempt whose outcome is unknown (R6 S3,
 * ADR-0013 D3; named in ADR-0005).
 *
 * Looks the orders up by both external_* values of the attempt and a creation date lower bound, one page,
 * one request, no retry. Implementations return identifiers, statuses and waybills only: never the sender,
 * the recipient or the raw response. An empty result does not prove that no order exists (ADR-0011).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface OrderQuery
{
    /** Page size asked for; more matching orders than this make the result truncated. */
    public const PAGE_SIZE = 10;

    /**
     * @param ApiProfile          $profile       profile of the environment recorded on the shipment, never the channel's current one
     * @param OrderLookupCriteria $criteria      the attempt's external_* pair and the date lower bound
     * @param string              $correlationId correlation id of the check, passed to the transport logs
     *
     * @throws PolkurierApiException categorized and sanitized; MalformedResponse when an order does not echo the pair asked for
     */
    public function findByExternalIds(ApiProfile $profile, OrderLookupCriteria $criteria, string $correlationId): FoundOrders;
}
