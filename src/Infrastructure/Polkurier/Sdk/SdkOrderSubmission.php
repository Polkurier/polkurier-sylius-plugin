<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\OrderSubmission;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionIdentity;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;
use Polkurier\Webservice\Dto\Response\Order\CreatedOrderMessage;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * OrderSubmission of the `http` transport: one `create_order` call carrying the attempt's external ids.
 *
 * The message is built by SdkShipmentMessageFactory before the executor is entered, so a request the wire
 * cannot carry is refused with nothing sent. The `external_application_id` / `external_order_id` pair of
 * the identity is set on the SDK order (`external_order_number` is deliberately not sent) so that a lost
 * answer can be reconciled with `get_orders`. The order also carries the plugin's `platform`
 * (PlatformTaggedOrder). The call goes through SdkCallExecutor exactly once: there is no retry and no
 * catch-and-resend, because `create_order` is not idempotent on the service side.
 *
 * The answer is untrusted and the SDK reads it leniently (a missing order number becomes an empty string,
 * a missing price 0.0). An order number of the wrong shape means the order may exist but cannot be
 * identified, so it is reported as a malformed response (requestSent and mayHaveBeenApplied are both true,
 * the caller records the attempt as unknown). Secondary fields are lenient: bad waybills, tracking URL,
 * shipment code, consign id and prices are dropped instead of failing an order that was created. Logs carry
 * the correlation id and counts only, never values.
 *
 * @internal
 */
final class SdkOrderSubmission implements OrderSubmission
{
    /** Upper bound of a believable price, in PLN; anything above is dropped. */
    public const MAX_PRICE_PLN = 100_000;

    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly SdkShipmentMessageFactory $messageFactory = new SdkShipmentMessageFactory(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function submit(ApiProfile $profile, ShipmentRequest $request, SubmissionIdentity $identity, string $correlationId): SubmittedOrder
    {
        $message = $this->messageFactory->createForSubmission($request);
        $message->order
            ->setExternalApplicationId($identity->applicationId)
            ->setExternalOrderId($identity->orderId);

        $created = $this->executor->execute(
            $profile,
            ApiOperation::CreateOrder,
            static fn (PolkurierWebservice $webservice): CreatedOrderMessage => $webservice->orders()->createOrder($message),
            $correlationId,
        );

        return $this->toSubmittedOrder($created, $profile, $correlationId);
    }

    private function toSubmittedOrder(CreatedOrderMessage $created, ApiProfile $profile, string $correlationId): SubmittedOrder
    {
        if (1 !== preg_match(SubmittedOrder::ORDER_NUMBER_PATTERN, $created->orderNumber)) {
            $this->logger->warning('Polkurier create_order response was rejected as malformed.', $this->context($profile, $correlationId) + ['waybills' => count($created->label)]);

            throw new TransportException(ApiOperation::CreateOrder, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        $waybills = [];
        foreach ($created->label as $waybill) {
            if (is_string($waybill) && 1 === preg_match(SubmittedOrder::TOKEN_PATTERN, $waybill) && count($waybills) < SubmittedOrder::MAX_WAYBILLS) {
                $waybills[] = $waybill;
            }
        }
        $trackingUrl = null !== $created->trackingUri && SubmittedOrder::isHttpsUrl($created->trackingUri) ? $created->trackingUri : null;
        $shipmentCode = self::token($created->shipmentCode);
        $consignId = self::token($created->consignId);
        $net = self::price($created->priceNet);
        $gross = self::price($created->priceGross);
        if (null !== $net && null !== $gross && $gross < $net) {
            $net = $gross = null;
        }
        $unpaid = self::minor($created->unpaidAmount);

        $dropped = [
            'waybills' => count($created->label) - count($waybills),
            'tracking_url' => null !== $created->trackingUri && '' !== $created->trackingUri && null === $trackingUrl ? 1 : 0,
            'tokens' => (self::given($created->shipmentCode) && null === $shipmentCode ? 1 : 0) + (self::given($created->consignId) && null === $consignId ? 1 : 0),
            'prices' => (null === $net ? 1 : 0) + (null === $gross ? 1 : 0) + (null === $unpaid ? 1 : 0),
        ];
        if (0 < array_sum($dropped)) {
            $this->logger->warning('Polkurier create_order response had unusable secondary fields.', $this->context($profile, $correlationId) + ['dropped' => $dropped]);
        }

        return new SubmittedOrder(
            $created->orderNumber,
            $waybills,
            $trackingUrl,
            $net,
            $gross,
            $unpaid,
            $created->paid,
            $shipmentCode,
            $consignId,
        );
    }

    /**
     * @return array<string, string>
     */
    private function context(ApiProfile $profile, string $correlationId): array
    {
        return [
            'correlation_id' => $correlationId,
            'operation' => ApiOperation::CreateOrder->value,
            'host' => $profile->getHost(),
            'environment' => $profile->getEnvironment()->value,
        ];
    }

    private static function given(?string $value): bool
    {
        return null !== $value && '' !== $value;
    }

    private static function token(?string $value): ?string
    {
        return null !== $value && 1 === preg_match(SubmittedOrder::TOKEN_PATTERN, $value) ? $value : null;
    }

    /** The SDK turns a missing price into 0.0, so a zero price is no price at all. */
    private static function price(float $pln): ?int
    {
        $minor = self::minor($pln);

        return 0 === $minor ? null : $minor;
    }

    private static function minor(float $pln): ?int
    {
        if (!is_finite($pln) || $pln < 0 || $pln > self::MAX_PRICE_PLN) {
            return null;
        }

        return (int) round($pln * 100);
    }
}
