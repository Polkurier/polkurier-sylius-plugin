<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Port of the combined `get_protocol` (R7b-P2, ADR-0033 P13): one handover protocol for several created orders of one
 * Polkurier account, the list a courier signs when collecting the parcels.
 *
 * Kept apart from ProtocolProvider so the single-order contract stays as it is, symmetric to LabelBundleProvider. The
 * service groups the orders itself by carrier family and sender address into one PDF and silently skips numbers it
 * cannot serve (unknown, another account's, cancelled, without a waybill; `docs/api-contracts.md` §6.7a), with no list
 * of the skipped ones: the caller sends only numbers it checked and tells the administrator how many orders to expect.
 * Only PDF is accepted, with the size limit of LabelDocument. The file carries the senders' and recipients' personal
 * data and is never stored. An implementation sends exactly one request and never retries.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ProtocolBundleProvider
{
    /** Upper bound of order numbers in one call; the configured `bulk.max_shipments` never exceeds it. */
    public const MAX_TARGETS = 200;

    /**
     * Fetches the handover protocol of the orders as one PDF document.
     *
     * @param ApiProfile        $profile       profile recorded on all the orders, which must belong to that one account
     * @param list<LabelTarget> $targets       the orders, at least one and at most MAX_TARGETS, each number once
     * @param string            $correlationId correlation id shared by the audit rows of all orders, passed to the transport logs
     *
     * @return LabelDocument the PDF; never empty and never larger than LabelDocument::MAX_BYTES
     *
     * @throws \InvalidArgumentException when the list is empty, too long or names a number twice; nothing is sent
     * @throws PolkurierApiException     categorized and sanitized; "no protocols to fetch" (every number skipped) is a
     *                                   business rejection; an empty, too large, missing or non-PDF file is a
     *                                   MalformedResponse
     */
    public function fetchMany(ApiProfile $profile, array $targets, string $correlationId): LabelDocument;
}
