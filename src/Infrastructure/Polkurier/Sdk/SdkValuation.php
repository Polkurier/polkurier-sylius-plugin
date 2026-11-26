<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnknownApiErrorException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\Result\ServiceQuote;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationListResult;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationOutcome;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationResult;
use Polkurier\SyliusPlugin\Application\Port\Valuation;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer\DisplayText;
use Polkurier\Webservice\Dto\Response\Order\ValuationMessage;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Valuation of the `http` transport: one `order_valuation_v2` call for the request's own service.
 *
 * The message is built by SdkShipmentMessageFactory before the executor is entered, so a request the
 * wire cannot carry never uses the rate-limit budget. The call runs through SdkCallExecutor (host
 * allowlist, shared guard, sanitized error taxonomy). With a service code the API answers with one
 * object, which the SDK returns as a list of one.
 *
 * The answer is untrusted and the SDK reads it leniently (a missing or non-numeric price becomes 0.0,
 * a missing flag false). A response for another service, more than one quote, or a priced quote whose
 * net price is not positive, whose gross price is below the net one or which exceeds MAX_PRICE_PLN is
 * reported as a malformed response, never shown as a price. A missing `shipment` or `available` flag
 * fails closed as "cannot carry" or "unavailable".
 * `EMPTY_VALUATION` (28) becomes ValuationOutcome::NoValuation. The unavailability text may contain
 * HTML and the recipient's name: it is reduced to plain single-line text and never logged.
 *
 * quoteAll() sends the same message without `returnvaluations`, so the API prices every service the account
 * can use. The service-specific `additional_fields` and `pickup` blocks are removed first (W6-D7): they only
 * concern the request's own service and do not change the list. The answer must be a list of at most
 * MAX_LIST_ITEMS items, else it is malformed as a whole. Single items that are not quotes, carry an invalid
 * code or price, or repeat a code are dropped and counted (`rejected`); `shipment=false` items are services that
 * cannot carry the shipment and are omitted without being counted.
 *
 * @internal
 */
final class SdkValuation implements Valuation
{
    /** Upper bound of a believable quote, in PLN; anything above is treated as a malformed response. */
    public const MAX_PRICE_PLN = 100_000;

    public const REASON_MAX_LENGTH = 200;

    /** Upper bound of a believable service list; a longer answer is treated as malformed. */
    public const MAX_LIST_ITEMS = 200;

    private const EMPTY_VALUATION_CODE = 'EMPTY_VALUATION';

    private const EMPTY_VALUATION_STATUS = 28;

    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly SdkShipmentMessageFactory $messageFactory = new SdkShipmentMessageFactory(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function quote(ApiProfile $profile, ShipmentRequest $request): ValuationResult
    {
        $message = $this->messageFactory->create($request);
        $serviceCode = $request->getServiceCode();
        $correlationId = CorrelationId::generate();

        try {
            /** @var array<mixed> $quotes */
            $quotes = $this->executor->execute(
                $profile,
                ApiOperation::OrderValuation,
                static fn (PolkurierWebservice $webservice): array => $webservice->orders()->orderValuation($message, $serviceCode),
                $correlationId,
            );
        } catch (UnknownApiErrorException $error) {
            if (!self::isEmptyValuation($error)) {
                throw $error;
            }

            return new ValuationResult($serviceCode, ValuationOutcome::NoValuation);
        }

        $quote = 1 === count($quotes) ? reset($quotes) : null;
        $result = $quote instanceof ValuationMessage ? self::toResult($quote, $serviceCode) : null;
        if (null === $result) {
            $this->logger->warning('Polkurier valuation response was rejected as malformed.', [
                'correlation_id' => $correlationId,
                'operation' => ApiOperation::OrderValuation->value,
                'host' => $profile->getHost(),
                'environment' => $profile->getEnvironment()->value,
                'quotes' => count($quotes),
            ]);

            throw new TransportException(ApiOperation::OrderValuation, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        return $result;
    }

    public function quoteAll(ApiProfile $profile, ShipmentRequest $request): ValuationListResult
    {
        $message = $this->messageFactory->create($request);
        // Both blocks concern the request's own service only and do not change the list.
        $message->order->setAdditionalFields([]);
        $message->order->setPickup(null);
        $correlationId = CorrelationId::generate();

        try {
            /** @var array<mixed> $items */
            $items = $this->executor->execute(
                $profile,
                ApiOperation::OrderValuation,
                static fn (PolkurierWebservice $webservice): array => $webservice->orders()->orderValuation($message, null),
                $correlationId,
            );
        } catch (UnknownApiErrorException $error) {
            if (!self::isEmptyValuation($error)) {
                throw $error;
            }

            return new ValuationListResult([]);
        }

        if (!array_is_list($items) || count($items) > self::MAX_LIST_ITEMS) {
            $this->logger->warning('Polkurier valuation list was rejected as malformed.', $this->logContext($profile, $correlationId) + ['items' => count($items)]);

            throw new TransportException(ApiOperation::OrderValuation, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        $quotes = [];
        $rejected = 0;
        foreach ($items as $item) {
            if (!$item instanceof ValuationMessage || 1 !== preg_match(Carrier::CODE_PATTERN, $item->serviceCode) || isset($quotes[$item->serviceCode])) {
                ++$rejected;

                continue;
            }
            if (!$item->shipment) {
                continue;
            }
            $quote = self::toServiceQuote($item);
            if (null === $quote) {
                ++$rejected;

                continue;
            }
            $quotes[$quote->serviceCode] = $quote;
        }
        if ($rejected > 0) {
            $this->logger->warning('Polkurier valuation list held malformed items.', $this->logContext($profile, $correlationId) + ['items' => count($items), 'rejected' => $rejected]);
        }

        return new ValuationListResult(array_values($quotes), $rejected);
    }

    /**
     * @return array<string, mixed> context free of personal data
     */
    private function logContext(ApiProfile $profile, string $correlationId): array
    {
        return [
            'correlation_id' => $correlationId,
            'operation' => ApiOperation::OrderValuation->value,
            'host' => $profile->getHost(),
            'environment' => $profile->getEnvironment()->value,
        ];
    }

    private static function toServiceQuote(ValuationMessage $item): ?ServiceQuote
    {
        $name = DisplayText::singleLine($item->serviceName, Carrier::NAME_MAX_LENGTH) ?? '';
        if (!$item->available) {
            return new ServiceQuote($item->serviceCode, $name, ValuationOutcome::Unavailable, unavailableReason: self::reason($item->unavailableMessage));
        }
        $prices = self::prices($item);

        return null === $prices ? null : new ServiceQuote($item->serviceCode, $name, ValuationOutcome::Priced, $prices[0], $prices[1]);
    }

    private static function isEmptyValuation(UnknownApiErrorException $error): bool
    {
        $code = $error->getApiErrorCode();

        return null !== $code
            ? self::EMPTY_VALUATION_CODE === $code
            : self::EMPTY_VALUATION_STATUS === $error->getApiStatusCode();
    }

    private static function toResult(ValuationMessage $quote, string $serviceCode): ?ValuationResult
    {
        // The single-carrier answer is assumed to repeat the code; one that names another service is not ours.
        if ('' !== $quote->serviceCode && $serviceCode !== $quote->serviceCode) {
            return null;
        }

        if (!$quote->shipment) {
            return new ValuationResult($serviceCode, ValuationOutcome::CannotCarry);
        }
        if (!$quote->available) {
            return new ValuationResult($serviceCode, ValuationOutcome::Unavailable, unavailableReason: self::reason($quote->unavailableMessage));
        }

        $prices = self::prices($quote);

        return null === $prices ? null : new ValuationResult($serviceCode, ValuationOutcome::Priced, $prices[0], $prices[1]);
    }

    /**
     * Validates the prices of a quote, the rule shared by quote() and quoteAll().
     *
     * The SDK turns a missing or non-numeric price into 0.0, so a zero price is no price at all.
     *
     * @return array{int, int}|null net and gross in grosze, null when the prices are not believable
     */
    private static function prices(ValuationMessage $quote): ?array
    {
        $net = self::minor($quote->netPrice);
        $gross = self::minor($quote->grossPrice);
        if (null === $net || null === $gross || 0 === $net || $gross < $net) {
            return null;
        }

        return [$net, $gross];
    }

    private static function minor(float $pln): ?int
    {
        if (!is_finite($pln) || $pln < 0 || $pln > self::MAX_PRICE_PLN) {
            return null;
        }

        return (int) round($pln * 100);
    }

    private static function reason(string $message): ?string
    {
        // Script and style bodies are code, not part of the explanation.
        $message = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#isu', ' ', $message);
        $text = html_entity_decode(strip_tags($message), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return DisplayText::singleLine($text, self::REASON_MAX_LENGTH);
    }
}
