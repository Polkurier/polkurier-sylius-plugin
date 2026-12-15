<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\BankAccountSignal;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\BankAccountSignalKind;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\BankAccountVerificationAttempt;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerificationStore;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;

/**
 * Payout account verification over the attempt rows (W3, ADR-0021): reads the latest bank-account refusal of
 * `create_order` or successful verification and records each verification call as a `verify_bank_account` row
 * (unique_marker NULL), so no table of its own is needed.
 *
 * Infrastructure part of the DoctrineShipmentSubmissionStore facade, which creates it on its own connection and
 * delegates BankAccountVerificationStore to it; the service container knows only the facade. Writes go through the
 * shared SubmissionTransaction and ShipmentAttemptWriter.
 *
 * @internal
 */
final class DoctrineBankAccountVerificationStore implements BankAccountVerificationStore
{
    private const ATTEMPTS = 'polkurier_shipment_attempt';

    public function __construct(
        private readonly Connection $connection,
        private readonly SubmissionTransaction $transaction,
        private readonly ShipmentAttemptWriter $attempts,
    ) {
    }

    /**
     * Reads the latest settled `create_order` attempt or successful verification of the shipment with one indexed
     * SELECT; a pending `create_order` and a failed verification are not candidates.
     *
     * @param int $shipmentId Sylius shipment id
     *
     * @return BankAccountSignal|null the signal, or null when there is none or the row is unreadable
     */
    public function latestSignal(int $shipmentId): ?BankAccountSignal
    {
        $row = $this->connection->fetchAssociative(
            'SELECT operation, api_error_code, account_key, started_at, finished_at FROM ' . self::ATTEMPTS
            . ' WHERE shipment_id = :shipment AND ((operation = :create AND result <> :pending) OR (operation = :verify AND result = :verified))'
            . ' ORDER BY started_at DESC, id DESC LIMIT 1',
            [
                'shipment' => $shipmentId,
                'create' => AttemptOperation::CreateOrder->value,
                'pending' => AttemptResult::Pending->value,
                'verify' => AttemptOperation::VerifyBankAccount->value,
                'verified' => AttemptResult::Verified->value,
            ],
        );
        if (false === $row) {
            return null;
        }

        $kind = AttemptOperation::VerifyBankAccount->value === $row['operation']
            ? BankAccountSignalKind::Verified
            : (is_string($row['api_error_code']) ? BankAccountSignalKind::tryFrom($row['api_error_code']) : null);
        $at = RowValue::date($row['finished_at']) ?? RowValue::date($row['started_at']);
        if (null === $kind || null === $at) {
            return null;
        }

        return new BankAccountSignal($kind, is_string($row['account_key']) ? $row['account_key'] : null, $at);
    }

    /**
     * Records one verification call as a `verify_bank_account` row that takes the order identity (external ids,
     * `polkurier_shipment_id`) from the latest `create_order` row of the shipment, the one that was refused.
     *
     * @param int                            $shipmentId Sylius shipment id
     * @param BankAccountVerificationAttempt $attempt    the verification call to record
     *
     * @throws SubmissionConflictException when the shipment has no `create_order` row or the shipment/admin is gone
     */
    public function record(int $shipmentId, BankAccountVerificationAttempt $attempt): void
    {
        $this->transaction->guarded(function () use ($shipmentId, $attempt): void {
            $create = $this->connection->fetchAssociative(
                'SELECT polkurier_shipment_id, external_application_id, external_order_id FROM ' . self::ATTEMPTS
                . ' WHERE shipment_id = :shipment AND operation = :create ORDER BY id DESC LIMIT 1',
                ['shipment' => $shipmentId, 'create' => AttemptOperation::CreateOrder->value],
            );
            if (false === $create) {
                throw new SubmissionConflictException('The shipment has no order attempt to verify the account for.');
            }

            $this->attempts->insert(
                shipmentId: $shipmentId,
                polkurierShipmentId: RowValue::integerOrNull($create['polkurier_shipment_id']),
                operation: AttemptOperation::VerifyBankAccount,
                environment: $attempt->environment->value,
                host: mb_substr($attempt->host, 0, 255),
                externalApplicationId: RowValue::text($create['external_application_id']),
                externalOrderId: RowValue::text($create['external_order_id']),
                correlationId: $attempt->correlationId,
                result: $attempt->result,
                simulated: (int) $attempt->simulated,
                adminUserId: $attempt->adminUserId,
                startedAt: $attempt->startedAt->format(RowValue::DATE_FORMAT),
                finishedAt: $attempt->finishedAt->format(RowValue::DATE_FORMAT),
                accountKey: $attempt->accountKey,
                failure: $attempt->failure,
            );
        });
    }
}
