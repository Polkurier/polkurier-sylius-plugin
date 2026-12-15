<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;

/**
 * The API refused a call with an error code that, by the API's own code, is raised before anything is stored.
 *
 * Unlike an unknown code, such a refusal proves a mutating call changed nothing, so the shipment goes back to
 * the draft instead of waiting for reconciliation. The first codes are the API 1.18.0 refusals of create_order
 * with cash on delivery: BANK_ACCOUNT_NOT_VERIFIED (35) and BANK_ACCOUNT_REQUIRED (36), which the API checks in
 * its order creator before saving the order, taking a payment or calling a carrier (confirmed against the API
 * code, ADR-0021). ADDITIONAL_SERVICE_UNAVAILABLE (23, weekend delivery) is checked while the order is built, before
 * the same steps (verified from the API code on 1.18.0 and 1.19.0, 2026-12-13). K4 phase 2 (API 1.19.0, ADR-0029; per-code verification status in docs/api-contracts.md, section 6.5) adds the
 * create_order codes 44-48 and FORBIDDEN (403), each carrying a RefusalReason set by the mapper, as does 23.
 * SdkExceptionMapper decides which codes qualify per operation.
 *
 * The account numbers the API listed as unverified are kept masked only (`•••• 1234`): enough for the admin to
 * recognise the account, never a full number in a message, a log or the database.
 *
 * @internal
 */
final class DefinitiveRefusalException extends PolkurierApiException
{
    /**
     * @param ApiOperation $operation     the refused call
     * @param bool         $requestSent   whether the HTTP client dispatched the request
     * @param string       $correlationId id shared with the log record
     * @param string       $apiErrorCode  sanitized `error_code` of the refusal
     * @param int|null     $apiStatusCode sanitized `status_code`, when the API sent one
     * @param list<string> $accountMasks  masked unverified accounts named by the API, if any
     * @param RefusalReason|null $reason  recognised reason of the code (K4 phase 2), set by the mapper per operation
     */
    public function __construct(
        ApiOperation $operation,
        bool $requestSent,
        string $correlationId,
        string $apiErrorCode,
        ?int $apiStatusCode = null,
        private readonly array $accountMasks = [],
        private readonly ?RefusalReason $reason = null,
    ) {
        parent::__construct($operation, $requestSent, $correlationId, $apiErrorCode, $apiStatusCode);
    }

    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Business;
    }

    /**
     * Masked accounts the API named in `unverified_bank_accounts`, for the admin message.
     *
     * @return list<string>
     */
    public function getAccountMasks(): array
    {
        return $this->accountMasks;
    }

    /**
     * The recognised reason of the refusal (K4 phase 2), or null for the bank-account and other refusals without one.
     */
    public function getReason(): ?RefusalReason
    {
        return $this->reason;
    }

    protected function provesNothingWasApplied(): bool
    {
        return true;
    }

    protected function describeDetails(): array
    {
        $details = [] === $this->accountMasks ? [] : ['accounts ' . \count($this->accountMasks)];
        if (null !== $this->reason) {
            $details[] = 'reason ' . $this->reason->value;
        }

        return $details;
    }
}
