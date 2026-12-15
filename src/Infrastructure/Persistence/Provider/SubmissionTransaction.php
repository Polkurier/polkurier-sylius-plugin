<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\RetryableException;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;

/**
 * Runs the writes of the submission store in one DBAL transaction (a savepoint when nested) and translates the
 * database failures a concurrent request causes into a SubmissionConflictException (ADR-0013).
 *
 * Infrastructure collaborator of DoctrineShipmentSubmissionStore, created by the facade on its own connection and
 * shared with DoctrineShipmentStatusStore, DoctrineShipmentLabelStore and DoctrineBankAccountVerificationStore. Nothing
 * is retried here, least of all a `create_order` settle. The DBAL exception is never chained into the conflict: its
 * message may quote the bound values.
 *
 * @internal
 */
final class SubmissionTransaction
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Runs one write of a reconciliation, release, cancellation or audit in a transaction and turns a vanished shipment
     * or admin user (foreign key), a deadlock or a lock wait timeout into a conflict, as claim() does.
     *
     * @param \Closure(): void $write the write to run
     *
     * @throws SubmissionConflictException on a foreign key violation, a deadlock or a lock wait timeout
     * @throws \Throwable                   any other failure of the write, unchanged
     */
    public function guarded(\Closure $write): void
    {
        try {
            $this->transactional($write);
        } catch (ForeignKeyConstraintViolationException) {
            throw new SubmissionConflictException('The shipment or the admin user no longer exists.');
        }
    }

    /**
     * Runs a write in a transaction and turns a deadlock or a lock wait timeout (DBAL RetryableException) into a
     * conflict: the transaction was rolled back because another write holds the rows, so the caller reports
     * "busy, try again" instead of failing.
     *
     * @param \Closure(): void $write the write to run
     *
     * @throws SubmissionConflictException on a deadlock or a lock wait timeout
     * @throws \Throwable                   any other failure of the write, unchanged
     */
    public function transactional(\Closure $write): void
    {
        try {
            $this->connection->transactional($write);
        } catch (RetryableException) {
            throw new SubmissionConflictException('The shipment is being written by another request.');
        }
    }
}
