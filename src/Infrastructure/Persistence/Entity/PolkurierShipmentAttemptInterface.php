<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Resource\Model\ResourceInterface;

/**
 * One recorded Polkurier operation on a Sylius shipment (table polkurier_shipment_attempt, ADR-0013).
 *
 * An audit row written before a `create_order` request is sent and completed with its outcome. It holds
 * identity, outcome and the safe error taxonomy only: never request or response bodies, API texts,
 * credentials or recipient data. Rows are inserted and updated by DoctrineShipmentSubmissionStore through
 * DBAL; this entity is the schema definition and a read-only view for tests and tooling. Registered as the
 * read-only Sylius resource "polkurier_sylius.shipment_attempt" for the operation log grid (ADR-0018 R9).
 *
 * @internal
 */
interface PolkurierShipmentAttemptInterface extends ResourceInterface
{
    public function getId(): ?int;

    public function getShipment(): ?ShipmentInterface;

    /** The draft row the attempt was made from; null after "restore defaults" deleted it. */
    public function getPolkurierShipment(): ?PolkurierShipmentInterface;

    /** An AttemptOperation value: `create_order`, `get_orders`, `status_sync` (manual status refresh) or `release` (manual, no API call). */
    public function getOperation(): string;

    public function getEnvironment(): string;

    public function getHost(): string;

    public function getExternalApplicationId(): string;

    public function getExternalOrderId(): string;

    public function getCorrelationId(): string;

    /** An AttemptResult value. */
    public function getResult(): string;

    /** An ApiErrorCategory value; null on success or while pending. */
    public function getErrorCategory(): ?string;

    public function getApiErrorCode(): ?string;

    public function getApiStatusCode(): ?int;

    /**
     * RefusalReason value of a recognised code-less create_order refusal (ADR-0029); null otherwise.
     */
    public function getRefusalReason(): ?string;

    /**
     * @return list<string>|null
     */
    public function getFieldPaths(): ?array;

    public function getRequestSent(): ?bool;

    public function getMayHaveBeenApplied(): ?bool;

    public function isSimulated(): bool;

    /** True for `create_order` rows: the unique (operation, external_order_id, unique_marker) index allows one per attempt id. */
    public function hasUniqueMarker(): bool;

    /** SubmissionAccountKey (sha256 hex) of the profile used; null for a release and for rows older than R6 S3. */
    public function getAccountKey(): ?string;

    /** Admin who triggered the attempt; null when unknown or deleted. */
    public function getAdminUser(): ?AdminUserInterface;

    public function getStartedAt(): \DateTimeImmutable;

    public function getFinishedAt(): ?\DateTimeImmutable;
}
