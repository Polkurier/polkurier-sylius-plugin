<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;

/**
 * The request data was rejected, either by the SDK before sending or by the API
 * (VALIDATION_ERROR, PARAMETER_INVALID).
 *
 * Only the wire paths of the offending fields are kept (e.g. "recipient.postcode"); validation
 * messages are dropped because they may quote the submitted values. A create_order address refusal (ADR-0029, K4)
 * may also carry the recognised RefusalReason, set by the transport adapter only when text and field keys agree.
 *
 * @internal
 */
final class ValidationFailedException extends PolkurierApiException
{
    /** The only API code that guarantees create_order stored nothing (docs/api-contracts.md, section 7). */
    public const NOTHING_STORED_ERROR_CODE = 'VALIDATION_ERROR';

    /**
     * @param list<string>       $fieldPaths sanitized wire paths of the rejected fields
     * @param RefusalReason|null $reason     recognised address refusal reason, if any
     */
    public function __construct(
        ?ApiOperation $operation,
        bool $requestSent,
        string $correlationId,
        ?string $apiErrorCode = null,
        ?int $apiStatusCode = null,
        private readonly array $fieldPaths = [],
        private readonly ?RefusalReason $reason = null,
    ) {
        parent::__construct($operation, $requestSent, $correlationId, $apiErrorCode, $apiStatusCode);
    }

    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Validation;
    }

    /**
     * @return list<string>
     */
    public function getFieldPaths(): array
    {
        return $this->fieldPaths;
    }

    /** Recognised address refusal reason (ADR-0029, K4), or null when only the field paths are known. */
    public function getReason(): ?RefusalReason
    {
        return $this->reason;
    }

    protected function provesNothingWasApplied(): bool
    {
        return self::NOTHING_STORED_ERROR_CODE === $this->getApiErrorCode();
    }

    protected function describeDetails(): array
    {
        $details = [] === $this->fieldPaths ? [] : ['fields ' . implode('|', $this->fieldPaths)];
        if (null !== $this->reason) {
            $details[] = 'reason ' . $this->reason->value;
        }

        return $details;
    }
}
