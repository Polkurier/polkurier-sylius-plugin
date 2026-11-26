<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Order returned by the OrderSubmission port after a successful `create_order` (R6).
 *
 * Values come from an untrusted response and are already checked by the adapter: the order number has
 * the documented shape, waybill numbers and the shipment code are short tokens, the tracking URL is an
 * https URL or null. Amounts are in grosze (PLN minor units). The SDK's response object is never passed
 * out of the adapter because it keeps the raw response. `simulated` is true when the mock transport
 * answered, so nobody takes a simulated order for a real one.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class SubmittedOrder
{
    /** Shape of a Polkurier order number, e.g. `1234-10` (assumed from the PDF example and the service code). */
    public const ORDER_NUMBER_PATTERN = '/^\d{1,12}-\d{1,6}\z/';

    /** Shape of a waybill number, shipment code or GLS consign id kept by the plugin. */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}\z/';

    public const MAX_WAYBILLS = 50;

    public const TRACKING_URL_MAX_LENGTH = 500;

    /** @var list<string> */
    public readonly array $waybills;

    /**
     * @param string       $orderNumber       Polkurier order number (`order_number`)
     * @param array<mixed>  $waybills          waybill numbers (`label[]`), checked here; may be empty (delayed label)
     * @param string|null  $trackingUrl       https track-and-trace URL, or null
     * @param int|null     $netPriceMinor     net price in grosze, null when the API gave none
     * @param int|null     $grossPriceMinor   gross price in grosze, null when the API gave none
     * @param int|null     $unpaidAmountMinor amount still to pay in grosze, null when unknown
     * @param bool         $paid              the API's `is_paid`
     * @param string|null  $shipmentCode      `shipment_code`, often null
     * @param string|null  $consignId         `consignid`, GLS only
     * @param bool         $simulated         whether the mock transport produced the order
     *
     * @throws \InvalidArgumentException when a value breaks the shapes above or an amount is negative
     */
    public function __construct(
        public readonly string $orderNumber,
        array $waybills = [],
        public readonly ?string $trackingUrl = null,
        public readonly ?int $netPriceMinor = null,
        public readonly ?int $grossPriceMinor = null,
        public readonly ?int $unpaidAmountMinor = null,
        public readonly bool $paid = false,
        public readonly ?string $shipmentCode = null,
        public readonly ?string $consignId = null,
        public readonly bool $simulated = false,
    ) {
        if (1 !== preg_match(self::ORDER_NUMBER_PATTERN, $orderNumber)) {
            throw new \InvalidArgumentException('The order number has an unexpected shape.');
        }
        if (count($waybills) > self::MAX_WAYBILLS) {
            throw new \InvalidArgumentException('Too many waybill numbers.');
        }
        $clean = [];
        foreach ($waybills as $waybill) {
            if (!is_string($waybill) || 1 !== preg_match(self::TOKEN_PATTERN, $waybill)) {
                throw new \InvalidArgumentException('A waybill number has an unexpected shape.');
            }
            $clean[] = $waybill;
        }
        $this->waybills = $clean;
        foreach ([$shipmentCode, $consignId] as $token) {
            if (null !== $token && 1 !== preg_match(self::TOKEN_PATTERN, $token)) {
                throw new \InvalidArgumentException('A shipment code or consign id has an unexpected shape.');
            }
        }
        if (null !== $trackingUrl && !self::isHttpsUrl($trackingUrl)) {
            throw new \InvalidArgumentException('The tracking URL must be an https URL.');
        }
        foreach ([$netPriceMinor, $grossPriceMinor, $unpaidAmountMinor] as $amount) {
            if (null !== $amount && $amount < 0) {
                throw new \InvalidArgumentException('Amounts must not be negative.');
            }
        }
    }

    /** Whether a value may be kept as the tracking URL: https, a host, printable and bounded. */
    public static function isHttpsUrl(string $url): bool
    {
        return strlen($url) <= self::TRACKING_URL_MAX_LENGTH &&
            1 !== preg_match('/[\x00-\x20\x7F]/', $url) &&
            'https' === parse_url($url, \PHP_URL_SCHEME) &&
            is_string(parse_url($url, \PHP_URL_HOST)) &&
            '' !== parse_url($url, \PHP_URL_HOST);
    }

    /** The default waybill: the first number of `label[]`, or null when the label is delayed. */
    public function defaultWaybill(): ?string
    {
        return $this->waybills[0] ?? null;
    }
}
