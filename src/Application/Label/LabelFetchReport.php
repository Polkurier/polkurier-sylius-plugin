<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * What FetchLabel and FetchProtocol tell the admin action (R7, ADR-0015; R7b, ADR-0033): the outcome, the PDF for Fetched only, a sanitized failure
 * and the order number that names the file. Never carries API texts or recipient data apart from the PDF itself.
 *
 * @internal
 */
final class LabelFetchReport
{
    /**
     * @param LabelFetchOutcome      $outcome           what the request ended with
     * @param string                 $correlationId     correlation id of the request
     * @param LabelFetchRefusal|null $refusal           set for Refused only, and always then
     * @param AttemptFailure|null    $failure           set for Unavailable, UnsupportedFormat and Failed, and always then
     * @param LabelDocument|null     $document          the PDF; set for Fetched only, and always then
     * @param ApiEnvironment|null    $environment       environment recorded on the shipment, when known
     * @param bool                   $simulated         whether the mock transport answered
     * @param string|null            $orderNumber       Polkurier order number, when known (names the file)
     * @param int|null               $retryAfterSeconds wait asked by a 429 answer, when known
     * @param ShipmentDocumentKind   $kind              which document was asked for (label or protocol, R7b)
     *
     * @throws \InvalidArgumentException when the fields do not fit the outcome
     */
    public function __construct(
        public readonly LabelFetchOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?LabelFetchRefusal $refusal = null,
        public readonly ?AttemptFailure $failure = null,
        public readonly ?LabelDocument $document = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
        public readonly ?string $orderNumber = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ShipmentDocumentKind $kind = ShipmentDocumentKind::Label,
    ) {
        if ((LabelFetchOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused request carries a refusal reason, and it always does.');
        }
        if (LabelFetchOutcome::UnsupportedFormat === $outcome && ShipmentDocumentKind::Label !== $kind) {
            throw new \InvalidArgumentException('Only a label can come in an unsupported format.');
        }
        if (LabelFetchRefusal::NoWaybill === $refusal && ShipmentDocumentKind::Protocol !== $kind) {
            throw new \InvalidArgumentException('Only a protocol request is refused for a missing waybill.');
        }
        if ((LabelFetchOutcome::Fetched === $outcome) !== (null !== $document)) {
            throw new \InvalidArgumentException('Only a fetched label carries the document, and it always does.');
        }
        $failed = \in_array($outcome, [LabelFetchOutcome::Unavailable, LabelFetchOutcome::UnsupportedFormat, LabelFetchOutcome::Failed], true);
        if ($failed !== (null !== $failure)) {
            throw new \InvalidArgumentException('Only an unsuccessful call carries a failure, and it always does.');
        }
        if (LabelFetchOutcome::Fetched === $outcome && null === $orderNumber) {
            throw new \InvalidArgumentException('A fetched label needs the order number that names the file.');
        }
    }

    /** A refusal before anything was called or recorded. */
    public static function refused(
        LabelFetchRefusal $refusal,
        string $correlationId,
        ?ApiEnvironment $environment = null,
        ShipmentDocumentKind $kind = ShipmentDocumentKind::Label,
    ): self {
        return new self(LabelFetchOutcome::Refused, $correlationId, $refusal, environment: $environment, kind: $kind);
    }
}
