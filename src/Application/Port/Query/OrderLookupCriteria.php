<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Query;

use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionIdentity;

/**
 * What OrderQuery looks orders up by (R6 S3).
 *
 * The external_* pair of the attempt and the creation date lower bound sent as `date_from` (a date only, in
 * the API's time zone, assumed Europe/Warsaw; forRecord() starts it a day before the attempt was submitted, as a margin). `description`
 * is the frozen description of the attempt: only the mock transport reads it, for its `[mock:*]` markers
 * (ADR-0013 D12, E12); the http adapter ignores it.
 *
 * `expectedOrderNumber` is set by status sync (R8, ADR-0016), which looks up an order it already knows. The
 * http adapter ignores it (the caller matches the number itself); the mock transport answers with that order,
 * so a simulated order can be refreshed without a marker. Reconciliation leaves it null.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class OrderLookupCriteria
{
    /** How far before the attempt's submission time the lookup starts, so a clock or time zone skew cannot hide the order. */
    private const DATE_FROM_MARGIN = '-1 day';

    public function __construct(
        public readonly SubmissionIdentity $identity,
        public readonly \DateTimeImmutable $createdFrom,
        public readonly string $description = '',
        public readonly ?string $expectedOrderNumber = null,
    ) {
    }

    /**
     * The lookup of a stored create attempt by its external_* pair: shared by reconciliation, the cancellation
     * check and status sync, so they all search the same window with the same description.
     *
     * @param ShipmentRecord $record              the attempt to look up; its request snapshot supplies the description
     * @param string|null    $expectedOrderNumber the already known order number (status sync), null for reconciliation
     *
     * @throws \InvalidArgumentException when the stored external_* pair has an invalid shape
     */
    public static function forRecord(ShipmentRecord $record, ?string $expectedOrderNumber = null): self
    {
        $description = $record->requestSnapshot['description'] ?? '';

        return new self(
            new SubmissionIdentity($record->externalApplicationId, $record->externalOrderId),
            $record->submittedAt->modify(self::DATE_FROM_MARGIN),
            \is_string($description) ? $description : '',
            $expectedOrderNumber,
        );
    }

    /** `date_from` as sent: Y-m-d of createdFrom in Europe/Warsaw. */
    public function dateFrom(): string
    {
        return $this->createdFrom->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d');
    }
}
