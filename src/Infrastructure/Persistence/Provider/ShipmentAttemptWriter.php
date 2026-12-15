<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;

/**
 * The single place that inserts a `polkurier_shipment_attempt` row (ADR-0013): the audit of every `create_order`,
 * `get_orders`, `cancel_order`, `get_label`, `status_sync` and `verify_bank_account` call and of the local release,
 * detach and resolve decisions.
 *
 * Infrastructure collaborator of DoctrineShipmentSubmissionStore, created by the facade on its own connection and
 * shared with DoctrineShipmentStatusStore, DoctrineShipmentLabelStore and DoctrineBankAccountVerificationStore. It
 * writes only identity, state and the safe error taxonomy (failureColumns()): no request or response body, API text
 * or credential. It runs inside the caller's transaction and decides nothing: the caller passes every value as it
 * should be stored, including the host already cut to the column where the caller does that and the identity copied
 * raw from an earlier attempt row.
 *
 * @internal
 */
final class ShipmentAttemptWriter
{
    private const TABLE = 'polkurier_shipment_attempt';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Inserts one attempt row with the columns in the store's fixed order.
     *
     * @param int                 $shipmentId            Sylius shipment id
     * @param int|null            $polkurierShipmentId   id of the `polkurier_shipment` row the attempt belongs to
     * @param AttemptOperation    $operation             the audited operation
     * @param mixed               $environment           environment value, or the raw value copied from another attempt row
     * @param mixed               $host                  API host as stored (the caller cuts it), or the raw copied value
     * @param mixed               $externalApplicationId external application id, or the raw copied value
     * @param string              $externalOrderId       external order id of the attempt
     * @param string              $correlationId         correlation id of this call, also in logs
     * @param AttemptResult       $result                the stored result
     * @param mixed               $simulated             0/1 for the mock transport, or the raw copied value
     * @param int|null            $adminUserId           admin who triggered the call, if any
     * @param string              $startedAt             start time in RowValue::DATE_FORMAT
     * @param string|null         $finishedAt            end time in RowValue::DATE_FORMAT; null leaves the column out (a pending row)
     * @param int|null            $uniqueMarker          1 for a `create_order` row only, NULL otherwise
     * @param string|null         $accountKey            SubmissionAccountKey of the profile used, if recorded
     * @param AttemptFailure|null $failure               failure taxonomy appended after the identity columns, if any
     *
     * @throws \Doctrine\DBAL\Exception when the insert fails (a unique or foreign key violation among others)
     */
    public function insert(
        int $shipmentId,
        ?int $polkurierShipmentId,
        AttemptOperation $operation,
        mixed $environment,
        mixed $host,
        mixed $externalApplicationId,
        string $externalOrderId,
        string $correlationId,
        AttemptResult $result,
        mixed $simulated,
        ?int $adminUserId,
        string $startedAt,
        ?string $finishedAt = null,
        ?int $uniqueMarker = null,
        ?string $accountKey = null,
        ?AttemptFailure $failure = null,
    ): void {
        $row = [
            'shipment_id' => $shipmentId,
            'polkurier_shipment_id' => $polkurierShipmentId,
            'operation' => $operation->value,
            'environment' => $environment,
            'host' => $host,
            'external_application_id' => $externalApplicationId,
            'external_order_id' => $externalOrderId,
            'correlation_id' => $correlationId,
            'result' => $result->value,
            'simulated' => $simulated,
            'admin_user_id' => $adminUserId,
            'started_at' => $startedAt,
        ];
        if (null !== $finishedAt) {
            $row['finished_at'] = $finishedAt;
        }
        $row['unique_marker'] = $uniqueMarker;
        $row['account_key'] = $accountKey;

        $this->connection->insert(self::TABLE, $row + (null === $failure ? [] : self::failureColumns($failure)));
    }

    /**
     * The safe failure taxonomy of an attempt row: category, cut error code, status code, refusal reason, at most
     * AttemptFailure::MAX_FIELD_PATHS field paths and the two "sent / may have been applied" flags.
     *
     * @param AttemptFailure $failure the sanitized failure
     *
     * @return array<string, int|string|null> the failure columns keyed by column name
     *
     * @throws \JsonException when the field paths cannot be encoded
     */
    public static function failureColumns(AttemptFailure $failure): array
    {
        $paths = array_slice($failure->fieldPaths, 0, AttemptFailure::MAX_FIELD_PATHS);

        return [
            'error_category' => $failure->category->value,
            'api_error_code' => null === $failure->apiErrorCode ? null : mb_substr($failure->apiErrorCode, 0, 64),
            'api_status_code' => $failure->apiStatusCode,
            'refusal_reason' => $failure->refusalReason?->value,
            'field_paths' => [] === $paths ? null : json_encode($paths, \JSON_THROW_ON_ERROR),
            'request_sent' => (int) $failure->requestSent,
            'may_have_been_applied' => (int) $failure->mayHaveBeenApplied,
        ];
    }
}
