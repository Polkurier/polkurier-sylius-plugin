<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnsupportedLabelFormatException;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Port of `get_label` (R7, ADR-0015; named LabelProvider in ADR-0005): the label of one created Polkurier order.
 *
 * Read-only on the Polkurier side, but the file carries the recipient's personal data: the caller hands it to the
 * administrator who asked and keeps no copy (ADR-0015 Q1). One order number per call, no `file_format` and only PDF
 * is accepted (Q2): the service answers in the format set for the carrier on the account, so another format is a
 * dedicated failure, not a document. An implementation sends at most one request and never retries.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface LabelProvider
{
    /**
     * Fetches the label of the order as a PDF document.
     *
     * @param ApiProfile  $profile       profile of the environment recorded on the shipment, never the channel's current one
     * @param LabelTarget $target        order number whose label is fetched (and the description read by the mock only)
     * @param string      $correlationId correlation id recorded with the attempt, passed to the transport logs
     *
     * @return LabelDocument the PDF bytes; never empty and never larger than LabelDocument::MAX_BYTES
     *
     * @throws UnsupportedLabelFormatException when the service sent a label that is not a PDF (ZPL, GIF, ...)
     * @throws PolkurierApiException           categorized and sanitized otherwise; an order the API does not know, a
     *                                         cancelled order and an order of another account are all a business
     *                                         rejection without a code (`docs/api-contracts.md` §6.7); an empty, too
     *                                         large or missing file is a MalformedResponse
     */
    public function fetch(ApiProfile $profile, LabelTarget $target, string $correlationId): LabelDocument;
}
