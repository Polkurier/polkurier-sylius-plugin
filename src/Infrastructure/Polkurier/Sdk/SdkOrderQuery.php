<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\Query\OrderLookupCriteria;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrder;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrders;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\Webservice\Dto\Request\Order\GetOrdersMessage;
use Polkurier\Webservice\Entity\Order;
use Polkurier\Webservice\Enum\Order\OrderStatusCodeEnum;
use Polkurier\Webservice\PolkurierWebservice;
use Polkurier\Webservice\Serializer\ResponseDrift;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * OrderQuery of the `http` transport: one `get_orders` call filtered by both external_* values (R6 S3).
 *
 * Sits in the infrastructure layer behind the OrderQuery port and is used only to reconcile a
 * `create_order` attempt whose outcome is unknown. The message carries `date_from` (Y-m-d), the pair,
 * page 1 and OrderQuery::PAGE_SIZE; the call runs through SdkCallExecutor (host allowlist, shared guard,
 * sanitized error taxonomy) and is never retried here.
 *
 * The answer is untrusted. Every order must echo the pair asked for, otherwise the whole answer is a
 * malformed response. Order numbers, waybills and codes are checked against the shapes of SubmittedOrder,
 * the tracking URL must be https. An order is cancelled only when the SDK reads `status_code` as
 * OrderStatusCodeEnum::Canceled (`A`); an unknown or missing code is not cancelled, so it counts as active.
 * The result is truncated when the service reports more rows or pages than the page holds. Addresses,
 * the raw response and the SDK DTOs never leave this class, and nothing of the answer is logged.
 *
 * Status sync (R8, ADR-0016) reads the same rows for more: the raw status code, also one the SDK does not
 * know (the SDK reads it as null and reports it only as response drift, which this class reads inside the
 * executor callback), the status date and the delivery date. A date outside [the lookup's lower bound minus
 * a day, now plus a day] is implausible and dropped; an empty date ("") is already null in the SDK.
 *
 * @internal
 */
final class SdkOrderQuery implements OrderQuery
{
    /** Path suffix of the drift entry the SDK reports for an unknown `status_code` (by PHP property name). */
    private const STATUS_DRIFT_PROPERTY = 'statusCode';

    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    public function findByExternalIds(ApiProfile $profile, OrderLookupCriteria $criteria, string $correlationId): FoundOrders
    {
        $message = new GetOrdersMessage(
            dateFrom: new \DateTimeImmutable($criteria->dateFrom(), new \DateTimeZone('Europe/Warsaw')),
            pageSize: OrderQuery::PAGE_SIZE,
            page: 1,
            externalApplicationId: $criteria->identity->applicationId,
            externalOrderId: $criteria->identity->orderId,
        );

        $answer = $this->executor->execute(
            $profile,
            ApiOperation::GetOrders,
            static fn (PolkurierWebservice $webservice): array => [
                $webservice->orders()->getOrders($message),
                self::unknownStatusCodes($webservice->getLastResponseDrift()),
            ],
            $correlationId,
        );
        [$page, $unknownCodes] = $answer;
        $now = $this->clock?->now() ?? new \DateTimeImmutable();

        $orders = [];
        foreach (array_values($page->result) as $index => $row) {
            $order = $this->toFoundOrder($row, $criteria, $unknownCodes[$index] ?? null, $now);
            if (null === $order) {
                $this->logger->warning('Polkurier get_orders response was rejected as malformed.', [
                    'correlation_id' => $correlationId,
                    'operation' => ApiOperation::GetOrders->value,
                    'host' => $profile->getHost(),
                    'environment' => $profile->getEnvironment()->value,
                    'rows' => count($page->result),
                ]);

                throw new TransportException(ApiOperation::GetOrders, true, $correlationId, TransportFailureKind::MalformedResponse);
            }
            $orders[] = $order;
        }

        $truncated = $page->totalRows > count($orders) || $page->totalPages > 1 || count($orders) > OrderQuery::PAGE_SIZE;

        return new FoundOrders($orders, $truncated);
    }

    /** Null when the order does not echo the pair asked for or has no usable number. */
    private function toFoundOrder(Order $row, OrderLookupCriteria $criteria, ?string $unknownCode, \DateTimeImmutable $now): ?FoundOrder
    {
        if ($row->getExternalApplicationId() !== $criteria->identity->applicationId || $row->getExternalOrderId() !== $criteria->identity->orderId) {
            return null;
        }
        $number = $row->getNumber();
        if (null === $number || 1 !== preg_match(SubmittedOrder::ORDER_NUMBER_PATTERN, $number)) {
            return null;
        }

        $status = $row->getStatusCode();
        $statusCode = $status?->value ?? $unknownCode;
        $tracking = $row->getTrackingUri();
        $date = $row->getDate();

        return new FoundOrder(
            $number,
            OrderStatusCodeEnum::Canceled === $status,
            $statusCode,
            self::waybills($row),
            null !== $tracking && SubmittedOrder::isHttpsUrl($tracking) ? $tracking : null,
            self::minor($row->getPriceNet()),
            self::minor($row->getPriceGross()),
            self::token($row->getShipmentCode()),
            self::token($row->getCourier()),
            null !== $date ? \DateTimeImmutable::createFromInterface($date) : null,
            false,
            self::plausible($row->getStatusDate(), $criteria, $now),
            self::plausible($row->getDeliveredDate(), $criteria, $now),
        );
    }

    /**
     * Raw `status_code` values the SDK could not read, by row index.
     *
     * The SDK maps an unknown enum value to null and records it as drift with a path such as
     * `result[0].statusCode`; only the index and a value matching FoundOrder::STATUS_CODE_PATTERN are kept.
     *
     * @param list<ResponseDrift> $drift drift of the get_orders call
     *
     * @return array<int, string>
     */
    private static function unknownStatusCodes(array $drift): array
    {
        $codes = [];
        foreach ($drift as $entry) {
            if (1 !== preg_match('/\[(\d+)\]\.' . self::STATUS_DRIFT_PROPERTY . '$/', $entry->path, $match) || !is_string($entry->value)) {
                continue;
            }
            $code = strtoupper(trim($entry->value));
            if (1 === preg_match(FoundOrder::STATUS_CODE_PATTERN, $code)) {
                $codes[(int) $match[1]] = $code;
            }
        }

        return $codes;
    }

    /** The date when it lies within [lower bound - 1 day, now + 1 day], else null. */
    private static function plausible(?\DateTimeInterface $date, OrderLookupCriteria $criteria, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (null === $date) {
            return null;
        }
        $date = \DateTimeImmutable::createFromInterface($date);
        if ($date < $criteria->createdFrom->modify('-1 day') || $date > $now->modify('+1 day')) {
            return null;
        }

        return $date;
    }

    /** @return list<string> */
    private static function waybills(Order $row): array
    {
        $numbers = array_map(static fn ($waybill): string => $waybill->number, $row->getWaybills());
        if ([] === $numbers) {
            $numbers = array_filter($row->getLabel() ?? [], is_string(...));
        }

        $clean = [];
        foreach ($numbers as $number) {
            if (1 === preg_match(SubmittedOrder::TOKEN_PATTERN, $number) && !in_array($number, $clean, true)) {
                $clean[] = $number;
            }
        }

        return array_slice($clean, 0, SubmittedOrder::MAX_WAYBILLS);
    }

    private static function token(?string $value): ?string
    {
        return null !== $value && 1 === preg_match(SubmittedOrder::TOKEN_PATTERN, $value) ? $value : null;
    }

    private static function minor(?float $pln): ?int
    {
        if (null === $pln || !is_finite($pln) || $pln < 0 || $pln > SdkValuation::MAX_PRICE_PLN) {
            return null;
        }

        return (int) round($pln * 100);
    }
}
