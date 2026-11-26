<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\ValidationFailedException;

/**
 * The safe, structured part of a failed attempt that may be stored and shown (R6).
 *
 * Only the error taxonomy is kept: category, the API's error and status codes, the paths of the fields
 * the API rejected and the two flags that decide the shipment's state. API texts, SDK messages and
 * request or response bodies are never part of it, because they can carry the recipient's data.
 *
 * @internal
 */
final class AttemptFailure
{
    public const MAX_FIELD_PATHS = 20;

    /**
     * @param ApiErrorCategory $category           taxonomy category of the failure
     * @param string|null      $apiErrorCode       sanitized `error_code` of the API, if any
     * @param int|null         $apiStatusCode      sanitized `status_code` of the API, if any
     * @param list<string>     $fieldPaths         sanitized paths of rejected fields (at most MAX_FIELD_PATHS)
     * @param bool             $requestSent        whether the request left the plugin
     * @param bool             $mayHaveBeenApplied whether the order may exist despite the failure
     */
    public function __construct(
        public readonly ApiErrorCategory $category,
        public readonly ?string $apiErrorCode = null,
        public readonly ?int $apiStatusCode = null,
        public readonly array $fieldPaths = [],
        public readonly bool $requestSent = false,
        public readonly bool $mayHaveBeenApplied = false,
    ) {
    }

    /**
     * Keeps the safe fields of an API exception; the exception's message is ignored.
     */
    public static function fromException(PolkurierApiException $exception): self
    {
        return new self(
            $exception->getCategory(),
            $exception->getApiErrorCode(),
            $exception->getApiStatusCode(),
            $exception instanceof ValidationFailedException
                ? array_slice(array_values($exception->getFieldPaths()), 0, self::MAX_FIELD_PATHS)
                : [],
            $exception->isRequestSent(),
            $exception->mayHaveBeenApplied(),
        );
    }

    /**
     * A failure found before anything was sent (local validation of the request or the SDK message).
     */
    public static function localValidation(): self
    {
        return new self(ApiErrorCategory::Validation);
    }
}
