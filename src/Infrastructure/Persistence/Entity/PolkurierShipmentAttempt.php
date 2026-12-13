<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Component\Core\Model\ShipmentInterface;

/**
 * Doctrine entity of polkurier_shipment_attempt (ADR-0013): the audit trail of Polkurier operations.
 *
 * Persistence layer, next to PolkurierShipment. It is mapped for the schema (foreign keys, unique and
 * query indexes) and for read access; the rows are written by DoctrineShipmentSubmissionStore with
 * conditional SQL so that a lost race never closes the entity manager. The mapping is `read-only`, so a
 * flush never writes it; it is the read-only Sylius resource "polkurier_sylius.shipment_attempt" behind the
 * operation log grid (ADR-0018 R9).
 *
 * @internal
 */
class PolkurierShipmentAttempt implements PolkurierShipmentAttemptInterface
{
    private ?int $id = null;

    private ?ShipmentInterface $shipment = null;

    private ?PolkurierShipmentInterface $polkurierShipment = null;

    private string $operation = '';

    private string $environment = '';

    private string $host = '';

    private string $externalApplicationId = '';

    private string $externalOrderId = '';

    private string $correlationId = '';

    private string $result = '';

    private ?string $errorCategory = null;

    private ?string $apiErrorCode = null;

    private ?int $apiStatusCode = null;

    private ?string $refusalReason = null;

    /** @var list<string>|null */
    private ?array $fieldPaths = null;

    private ?bool $requestSent = null;

    private ?bool $mayHaveBeenApplied = null;

    private bool $simulated = false;

    /** 1 for `create_order` rows, NULL otherwise; part of the unique (operation, external_order_id, unique_marker) index. */
    private ?bool $uniqueMarker = null;

    private ?string $accountKey = null;

    private ?AdminUserInterface $adminUser = null;

    private ?\DateTimeImmutable $startedAt = null;

    private ?\DateTimeImmutable $finishedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getShipment(): ?ShipmentInterface
    {
        return $this->shipment;
    }

    public function getPolkurierShipment(): ?PolkurierShipmentInterface
    {
        return $this->polkurierShipment;
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getExternalApplicationId(): string
    {
        return $this->externalApplicationId;
    }

    public function getExternalOrderId(): string
    {
        return $this->externalOrderId;
    }

    public function getCorrelationId(): string
    {
        return $this->correlationId;
    }

    public function getResult(): string
    {
        return $this->result;
    }

    public function getErrorCategory(): ?string
    {
        return $this->errorCategory;
    }

    public function getApiErrorCode(): ?string
    {
        return $this->apiErrorCode;
    }

    public function getApiStatusCode(): ?int
    {
        return $this->apiStatusCode;
    }

    public function getRefusalReason(): ?string
    {
        return $this->refusalReason;
    }

    public function getFieldPaths(): ?array
    {
        return $this->fieldPaths;
    }

    public function getRequestSent(): ?bool
    {
        return $this->requestSent;
    }

    public function getMayHaveBeenApplied(): ?bool
    {
        return $this->mayHaveBeenApplied;
    }

    public function isSimulated(): bool
    {
        return $this->simulated;
    }

    public function hasUniqueMarker(): bool
    {
        return true === $this->uniqueMarker;
    }

    public function getAccountKey(): ?string
    {
        return $this->accountKey;
    }

    public function getAdminUser(): ?AdminUserInterface
    {
        return $this->adminUser;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt ?? throw new \LogicException('The attempt has not been loaded from the database.');
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }
}
