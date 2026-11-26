<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\PickupWindows;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupDay;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupWindowsResult;
use Polkurier\SyliusPlugin\Application\Port\Result\TimeWindow;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\InvalidShipmentRequestException;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Polkurier\Webservice\Dto\Request\Courier\GetPickupTimeMessage;
use Polkurier\Webservice\Dto\Response\Courier\PickupTimeMessage;
use Polkurier\Webservice\Dto\Response\Courier\TimeIntervalMessage;
use Polkurier\Webservice\Enum\Order\ShipmentTypeEnum;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * PickupWindows of the `http` transport: one `get_courier_pickup_time` call through the SDK (ADR-0011 P10).
 *
 * The request message is built (postcodes normalised) before the executor is entered, so an input the wire
 * cannot carry never spends rate-limit budget; the call itself runs through SdkCallExecutor (host
 * allowlist, shared guard, sanitized error taxonomy). The recipient postcode is optional: one that is not
 * a Polish postcode is left out rather than sent.
 *
 * The answer is untrusted and read leniently: entries without a date and windows that cannot be read or
 * end before they start are dropped and counted, at most MAX_DAYS days and MAX_WINDOWS_PER_DAY windows per
 * day are kept, and times are taken as the Europe/Warsaw wall-clock values the API gives (no conversion).
 * A non-empty answer in which every entry is unreadable is a malformed response; an empty list is a valid
 * "no pickup days". Postcodes and dates are never logged.
 *
 * @internal
 */
final class SdkPickupWindows implements PickupWindows
{
    public const MAX_DAYS = 14;

    public const MAX_WINDOWS_PER_DAY = 48;

    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function list(ApiProfile $profile, PickupWindowQuery $query): PickupWindowsResult
    {
        $message = self::message($query);
        $correlationId = CorrelationId::generate();

        /** @var array<mixed> $entries */
        $entries = $this->executor->execute(
            $profile,
            ApiOperation::GetCourierPickupTime,
            static fn (PolkurierWebservice $webservice): array => $webservice->courier()->getCourierPickupTime($message),
            $correlationId,
        );

        $days = [];
        $rejected = 0;
        foreach ($entries as $entry) {
            $day = $entry instanceof PickupTimeMessage ? self::toDay($entry, $rejected) : null;
            if (null === $day) {
                ++$rejected;

                continue;
            }
            if (count($days) < self::MAX_DAYS) {
                $days[] = $day;
            }
        }

        if ([] === $days && [] !== $entries) {
            $this->logger->warning('Polkurier pickup time response was rejected as malformed.', [
                'correlation_id' => $correlationId,
                'operation' => ApiOperation::GetCourierPickupTime->value,
                'host' => $profile->getHost(),
                'environment' => $profile->getEnvironment()->value,
                'entries' => count($entries),
            ]);

            throw new TransportException(ApiOperation::GetCourierPickupTime, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        return new PickupWindowsResult($days, false, $rejected);
    }

    /**
     * @throws InvalidShipmentRequestException when the sender postcode is not a Polish postcode
     */
    private static function message(PickupWindowQuery $query): GetPickupTimeMessage
    {
        $from = WireFormat::polishPostcode($query->senderPostcode)
            ?? throw InvalidShipmentRequestException::forField('shipfrom');
        $to = null !== $query->recipientPostcode && 'PL' === $query->recipientCountry ? WireFormat::polishPostcode($query->recipientPostcode) : null;

        return new GetPickupTimeMessage($query->serviceCode, $from, $to, ShipmentTypeEnum::from($query->shipmentType->value));
    }

    private static function toDay(PickupTimeMessage $entry, int &$rejected): ?PickupDay
    {
        if (!$entry->pickupDate instanceof \DateTimeInterface) {
            return null;
        }

        $windows = [];
        foreach ($entry->time as $interval) {
            $window = self::toWindow($interval);
            if (null === $window) {
                ++$rejected;

                continue;
            }
            if (count($windows) < self::MAX_WINDOWS_PER_DAY) {
                $windows[] = $window;
            }
        }

        return new PickupDay($entry->pickupDate->format('Y-m-d'), $windows);
    }

    private static function toWindow(TimeIntervalMessage $interval): ?TimeWindow
    {
        if (!$interval->timeFrom instanceof \DateTimeInterface || !$interval->timeTo instanceof \DateTimeInterface) {
            return null;
        }

        $from = $interval->timeFrom->format('H:i');
        $to = $interval->timeTo->format('H:i');

        return $from < $to ? new TimeWindow($from, $to) : null;
    }
}
