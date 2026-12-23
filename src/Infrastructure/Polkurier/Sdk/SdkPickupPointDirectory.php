<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\PickupPointDirectory;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer\DisplayText;
use Polkurier\Webservice\Dto\Response\CourierPoint;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * PickupPointDirectory of the `http` transport: one `get_courier_point` call through the SDK
 * (ADR-0009, decision 3).
 *
 * Runs through the checkout SdkCallExecutor (short timeouts, same host allowlist and rate-limit guard
 * as the admin calls). Before any request it refuses a provider the map widget does not know and an id
 * of the wrong shape, so a value typed by the browser never reaches the API unchecked. The answer is
 * untrusted: it must describe the requested point of the requested provider and carry a country code;
 * display texts are cleaned and cut, and may be empty (the service sends no name for most networks and
 * may send no city, `docs/api-contracts.md` 6.10). A rejection is logged with its reason only, never
 * with the values.
 *
 * @internal
 */
final class SdkPickupPointDirectory implements PickupPointDirectory
{
    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function findPoint(ApiProfile $profile, string $provider, string $pointId): PickupPointLookupResult
    {
        if (!in_array($provider, PointServiceRegistry::PROVIDERS, true) || !PickupPoint::isValidId($pointId)) {
            return PickupPointLookupResult::rejected(false);
        }

        $correlationId = CorrelationId::generate();
        $answer = $this->executor->execute(
            $profile,
            ApiOperation::GetCourierPoint,
            static fn (PolkurierWebservice $webservice): ?CourierPoint => $webservice->courier()->getCourierPoint($pointId, [$provider]),
            $correlationId,
        );

        if (null === $answer) {
            return PickupPointLookupResult::notFound(false);
        }

        [$point, $reason] = self::toDomain($answer, $provider, $pointId);
        if (null === $point) {
            $this->logger->warning('Polkurier pickup point answer was rejected.', [
                'correlation_id' => $correlationId,
                'operation' => ApiOperation::GetCourierPoint->value,
                'host' => $profile->getHost(),
                'environment' => $profile->getEnvironment()->value,
                'reason' => $reason,
            ]);

            return PickupPointLookupResult::rejected(false);
        }

        return PickupPointLookupResult::found($point, false, $answer->send);
    }

    /**
     * @return array{0: PickupPoint, 1: null}|array{0: null, 1: string}
     */
    private static function toDomain(CourierPoint $answer, string $provider, string $pointId): array
    {
        // The service may normalise the case of an id; anything else means another point.
        if (0 !== strcasecmp($answer->id, $pointId) || !PickupPoint::isValidId($answer->id)) {
            return [null, 'id_mismatch'];
        }
        if ($answer->provider !== $provider) {
            return [null, 'provider_mismatch'];
        }
        $country = strtoupper(trim($answer->countryIso));
        if (1 !== preg_match('/^[A-Z]{2}$/', $country)) {
            return [null, 'country_missing'];
        }

        try {
            return [new PickupPoint(
                $provider,
                $answer->id,
                DisplayText::singleLine($answer->name, PickupPoint::NAME_MAX_LENGTH) ?? '',
                DisplayText::singleLine($answer->street, PickupPoint::STREET_MAX_LENGTH) ?? '',
                DisplayText::singleLine($answer->city, PickupPoint::CITY_MAX_LENGTH) ?? '',
                DisplayText::singleLine($answer->zip, PickupPoint::POSTCODE_MAX_LENGTH) ?? '',
                $country,
                $answer->cod,
            ), null];
        } catch (InvalidPickupPointException) {
            return [null, 'invalid_field'];
        }
    }
}
