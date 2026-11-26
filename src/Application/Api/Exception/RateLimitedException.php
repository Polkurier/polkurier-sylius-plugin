<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ApiOperation;

/**
 * The call was refused because of the request limit.
 *
 * Either the API answered TOO_MANY_REQUESTS (or HTTP 429), or the plugin refused locally because
 * its own budget is exhausted or the host is blocked after a 429. Every request sent during a
 * remote block extends it, which is why the plugin stops all traffic to the host.
 *
 * @internal
 */
final class RateLimitedException extends PolkurierApiException
{
    /**
     * @param int|null $retryAfterSeconds earliest moment a new attempt makes sense, when known
     * @param bool     $refusedLocally    true when the plugin refused without sending anything
     */
    public function __construct(
        ?ApiOperation $operation,
        bool $requestSent,
        string $correlationId,
        ?string $apiErrorCode = null,
        ?int $apiStatusCode = null,
        private readonly ?int $retryAfterSeconds = null,
        private readonly bool $refusedLocally = false,
    ) {
        parent::__construct($operation, $requestSent, $correlationId, $apiErrorCode, $apiStatusCode);
    }

    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::RateLimited;
    }

    public function getRetryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }

    public function isRefusedLocally(): bool
    {
        return $this->refusedLocally;
    }

    protected function describeDetails(): array
    {
        $details = [$this->refusedLocally ? 'refused locally' : 'refused by API'];
        if (null !== $this->retryAfterSeconds) {
            $details[] = 'retry after ' . $this->retryAfterSeconds . 's';
        }

        return $details;
    }
}
