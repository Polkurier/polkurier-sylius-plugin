<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;

/**
 * The API refused the request for a business reason and sent no error code (no funds, carrier refusal, order already cancelled, ...).
 *
 * The API text never reaches the message; the adapter may attach its cleaned form (ADR-0029). When the text matched
 * an allow-listed template of a refusal raised before anything is stored, the exception carries that reason and
 * proves nothing was applied, so the shipment goes back to the draft instead of waiting for reconciliation.
 *
 * @internal
 */
final class BusinessRejectionException extends PolkurierApiException
{
    /**
     * @param ApiOperation       $operation       the refused call
     * @param bool               $requestSent     whether the HTTP client dispatched the request
     * @param string             $correlationId   id shared with the log record
     * @param string|null        $apiErrorCode    sanitized `error_code`, when the API sent one
     * @param int|null           $apiStatusCode   sanitized `status_code`, when the API sent one
     * @param RefusalReason|null $reason          recognised reason of an allow-listed refusal template, if any
     * @param bool               $provenNotStored whether the recognised refusal is raised before the API stores anything
     * @param array<string, string> $reasonParameters values the template named (`postcode`, `city`); kept in memory only,
     *                                               to point the admin at the matching draft field, never stored or logged
     */
    public function __construct(
        ApiOperation $operation,
        bool $requestSent,
        string $correlationId,
        ?string $apiErrorCode = null,
        ?int $apiStatusCode = null,
        private readonly ?RefusalReason $reason = null,
        private readonly bool $provenNotStored = false,
        #[\SensitiveParameter]
        private readonly array $reasonParameters = [],
    ) {
        parent::__construct($operation, $requestSent, $correlationId, $apiErrorCode, $apiStatusCode);
    }

    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Business;
    }

    /** Recognised reason of the refusal, or null for an unrecognised text. */
    public function getReason(): ?RefusalReason
    {
        return $this->reason;
    }

    /**
     * Values the recognised template named, e.g. `['postcode' => '00-101']`, to tell which address the refusal is about.
     *
     * @return array<string, string>
     */
    public function getReasonParameters(): array
    {
        return $this->reasonParameters;
    }

    protected function provesNothingWasApplied(): bool
    {
        return null !== $this->reason && $this->provenNotStored;
    }

    protected function describeDetails(): array
    {
        return null === $this->reason ? [] : ['reason ' . $this->reason->value];
    }
}
