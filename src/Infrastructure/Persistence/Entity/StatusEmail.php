<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

/**
 * Doctrine entity of polkurier_status_email (ADR-0027 K4, K15): one customer e-mail about one status of one Polkurier order.
 *
 * Persistence layer. Mapped for the schema (the unique pair and the retention index) and for read access only; the rows
 * are claimed, settled, read and pruned by DoctrineStatusEmailStore through DBAL. It holds identifiers, the outcome and
 * dates, never the customer's address or the content of the e-mail. It is not a Sylius resource.
 *
 * @internal
 */
class StatusEmail
{
    private ?int $id = null;

    private string $externalOrderId = '';

    private string $statusCode = '';

    private string $state = '';

    private int $attempts = 1;

    private string $correlationId = '';

    private ?\DateTimeImmutable $createdAt = null;

    private ?\DateTimeImmutable $finishedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getExternalOrderId(): string
    {
        return $this->externalOrderId;
    }

    public function getStatusCode(): string
    {
        return $this->statusCode;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getCorrelationId(): string
    {
        return $this->correlationId;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }
}
