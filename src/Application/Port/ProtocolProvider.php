<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Port of `get_protocol` (R7b, ADR-0033): the handover protocol of one created Polkurier order.
 *
 * Read-only on the Polkurier side; like the label, the file may carry personal data, so the caller hands it to the
 * administrator who asked and keeps no copy. The service generates protocols only for orders with a waybill and only
 * as a PDF. It reuses LabelTarget and LabelDocument, which hold the same invariants (order number shape, `%PDF-`
 * signature, size limit, no serialization). An implementation sends at most one request and never retries.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ProtocolProvider
{
    /**
     * Fetches the handover protocol of the order as a PDF document.
     *
     * @param ApiProfile  $profile       profile of the environment recorded on the shipment, never the channel's current one
     * @param LabelTarget $target        order number whose protocol is fetched (and the description read by the mock only)
     * @param string      $correlationId correlation id recorded with the attempt, passed to the transport logs
     *
     * @return LabelDocument the PDF bytes; never empty and never larger than LabelDocument::MAX_BYTES
     *
     * @throws PolkurierApiException categorized and sanitized; a service refusal (unknown, cancelled, foreign order or no
     *                               protocol) is a business rejection; an empty, too large, missing or non-PDF file is
     *                               a MalformedResponse
     */
    public function fetch(ApiProfile $profile, LabelTarget $target, string $correlationId): LabelDocument;
}
