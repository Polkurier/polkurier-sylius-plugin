<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * What FetchLabelBundle and FetchProtocolBundle tell the admin actions (ADR-0028 K14, ADR-0033 P13): the outcome,
 * the merged PDF for Fetched only, a sanitized failure, how many orders and parcels the file should hold, which
 * shipments made the request refuse and which document was asked for.
 *
 * The expected counts let the page warn that the service may still skip a number silently (`docs/api-contracts.md`
 * §6.7, §6.7a). Never carries API texts or recipient data apart from the PDF itself.
 *
 * @internal
 */
final class FetchLabelBundleReport
{
    /**
     * @param LabelBundleOutcome      $outcome            what the request ended with
     * @param string                  $correlationId      correlation id shared by the call and all its audit rows
     * @param LabelBundleRefusal|null $refusal            set for Refused only, and always then
     * @param AttemptFailure|null     $failure            set for Unavailable, UnsupportedFormat and Failed, and always then
     * @param LabelDocument|null      $document           the merged PDF; set for Fetched only, and always then
     * @param ApiEnvironment|null     $environment        environment recorded on the orders, when known
     * @param bool                    $simulated          whether the mock transport answered
     * @param int                     $orderCount         orders asked for in the call (0 when nothing was called)
     * @param int                     $parcelCount        waybills of those orders, i.e. the labels to expect
     * @param list<int>               $refusedShipmentIds shipments that made the bundle refuse or fail before the call
     * @param int|null                $retryAfterSeconds  wait asked by a 429 answer, when known
     * @param ShipmentDocumentKind    $kind               which document was asked for (combined label or protocol, R7b-P2)
     *
     * @throws \InvalidArgumentException when the fields do not fit the outcome
     */
    public function __construct(
        public readonly LabelBundleOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?LabelBundleRefusal $refusal = null,
        public readonly ?AttemptFailure $failure = null,
        public readonly ?LabelDocument $document = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
        public readonly int $orderCount = 0,
        public readonly int $parcelCount = 0,
        public readonly array $refusedShipmentIds = [],
        public readonly ?int $retryAfterSeconds = null,
        public readonly ShipmentDocumentKind $kind = ShipmentDocumentKind::Label,
    ) {
        if ((LabelBundleOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused request carries a refusal reason, and it always does.');
        }
        if (LabelBundleOutcome::UnsupportedFormat === $outcome && ShipmentDocumentKind::Label !== $kind) {
            throw new \InvalidArgumentException('Only a label can come in an unsupported format.');
        }
        if ((LabelBundleOutcome::Fetched === $outcome) !== (null !== $document)) {
            throw new \InvalidArgumentException('Only a fetched bundle carries the document, and it always does.');
        }
        $failed = \in_array($outcome, [LabelBundleOutcome::Unavailable, LabelBundleOutcome::UnsupportedFormat, LabelBundleOutcome::Failed], true);
        if ($failed !== (null !== $failure)) {
            throw new \InvalidArgumentException('Only an unsuccessful call carries a failure, and it always does.');
        }
        if (LabelBundleOutcome::Fetched === $outcome && ($orderCount < 1 || $parcelCount < $orderCount)) {
            throw new \InvalidArgumentException('A fetched bundle holds at least one order with at least one parcel each.');
        }
        if ($orderCount < 0 || $parcelCount < 0) {
            throw new \InvalidArgumentException('Counts cannot be negative.');
        }
    }

    /**
     * A refusal before anything was called or recorded.
     *
     * @param list<int> $refusedShipmentIds shipments at fault, when the refusal names any
     */
    public static function refused(
        LabelBundleRefusal $refusal,
        string $correlationId,
        array $refusedShipmentIds = [],
        ?ApiEnvironment $environment = null,
        ShipmentDocumentKind $kind = ShipmentDocumentKind::Label,
    ): self {
        return new self(LabelBundleOutcome::Refused, $correlationId, $refusal, environment: $environment, refusedShipmentIds: $refusedShipmentIds, kind: $kind);
    }
}
