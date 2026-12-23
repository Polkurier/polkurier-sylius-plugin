<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\PickupPoint;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Port\Result\MapToken;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Result of opening the Polkurier points map in the admin (ADR-0012 P3, ADR-0037).
 *
 * Shared by the recipient point card of a shipment draft and the drop-off point card of a sender. When Ready it carries
 * what the browser needs to start the widget: the map token, the map provider, the country to centre on and the
 * environment whose map host accepts the token. Otherwise it carries the correlation id of the log entry and, for a
 * failure, the error category. The token is hidden from dumps by MapToken itself and must only ever reach the browser
 * in the response of the admin's action.
 *
 * @internal
 */
final class PointsMapOpening
{
    /**
     * @param PointsMapOutcome      $outcome       how the request ended
     * @param string                $correlationId id of the log entry of this request
     * @param MapToken|null         $token         set only when Ready
     * @param string|null           $provider      map widget provider; set only when Ready
     * @param string|null           $countryCode   country (upper case) to centre the map on, when known
     * @param ApiEnvironment|null   $environment   environment of the profile that issued the token; set only when Ready
     * @param ApiErrorCategory|null $errorCategory set only when Failed
     *
     * @throws \InvalidArgumentException when the fields do not match the outcome
     */
    public function __construct(
        public readonly PointsMapOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?MapToken $token = null,
        public readonly ?string $provider = null,
        public readonly ?string $countryCode = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly ?ApiErrorCategory $errorCategory = null,
    ) {
        $ready = PointsMapOutcome::Ready === $outcome;
        if ($ready !== (null !== $token && null !== $provider && null !== $environment)) {
            throw new \InvalidArgumentException('Only a ready map carries a token, a provider and an environment, and it always does.');
        }
        if ((PointsMapOutcome::Failed === $outcome) !== (null !== $errorCategory)) {
            throw new \InvalidArgumentException('Only a failed opening carries an error category, and it always does.');
        }
    }
}
