<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnsupportedLabelFormatException;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Port of the combined `get_label` (ADR-0028 K14): one merged PDF for several created orders of one Polkurier account.
 *
 * Kept apart from LabelProvider so the single-label contract stays as it is. The service merges the labels of all
 * numbers into one PDF and silently skips numbers it cannot serve (unknown, another account's, cancelled, without a
 * waybill; `docs/api-contracts.md` §6.7), with no list of the skipped ones: the caller sends only numbers it checked
 * and tells the administrator how many labels to expect. No `file_format` is sent (it only works for one number) and
 * only PDF is accepted, with the same size limit and refusal of other formats as a single label. The file carries
 * the recipients' personal data and is never stored. An implementation sends exactly one request and never retries.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface LabelBundleProvider
{
    /** Upper bound of order numbers in one call; the configured `bulk.max_shipments` never exceeds it. */
    public const MAX_TARGETS = 200;

    /**
     * Fetches the merged label of the orders as one PDF document.
     *
     * @param ApiProfile        $profile       profile recorded on all the orders, which must belong to that one account
     * @param list<LabelTarget> $targets       the orders, at least one and at most MAX_TARGETS, each number once
     * @param string            $correlationId correlation id shared by the audit rows of all orders, passed to the transport logs
     *
     * @return LabelDocument the merged PDF; never empty and never larger than LabelDocument::MAX_BYTES
     *
     * @throws \InvalidArgumentException       when the list is empty, too long or names a number twice; nothing is sent
     * @throws UnsupportedLabelFormatException when the service sent a file that is not a PDF (ZPL, GIF, ...)
     * @throws PolkurierApiException           categorized and sanitized otherwise; "no labels to fetch" (every number
     *                                         skipped) is a business rejection; an empty, too large or missing file is
     *                                         a MalformedResponse
     */
    public function fetchMany(ApiProfile $profile, array $targets, string $correlationId): LabelDocument;
}
