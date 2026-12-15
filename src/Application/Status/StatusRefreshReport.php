<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * What RefreshShipmentStatus tells the admin presenter and the cron run (R8): outcome, the status read, whether it
 * changed, the safe failure, the environment and the API host. Never carries API texts or recipient data.
 *
 * @internal
 */
final class StatusRefreshReport
{
    /**
     * @param StatusRefreshOutcome      $outcome       what the refresh found
     * @param string                    $correlationId correlation id of the refresh
     * @param StatusRefreshRefusal|null $refusal       set for Refused only, and always then
     * @param StatusCheckFailure|null   $failure       set for NotFound, OrderMismatch and Failed, and always then
     * @param ApiEnvironment|null       $environment   environment recorded on the shipment, when known
     * @param bool                      $simulated     whether the mock transport answered
     * @param string|null               $orderNumber   number of the order refreshed, when known
     * @param string|null               $code          raw status code read (Refreshed only; null when the row had none)
     * @param bool                      $changed       whether the code differs from the one stored before (Refreshed only)
     * @param bool                      $waybillFilled whether the refresh brought the first waybill of an order that had none
     *                                                 (Refreshed only; R8 S4), so the caller may copy it to the Sylius shipment
     * @param string|null               $host          API host of the profile the check used or would have used, when known
     * @param string|null               $previousCode  status code stored before the refresh (Refreshed only; null when the row had none)
     *
     * @throws \InvalidArgumentException when the fields do not fit the outcome
     */
    public function __construct(
        public readonly StatusRefreshOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?StatusRefreshRefusal $refusal = null,
        public readonly ?StatusCheckFailure $failure = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
        public readonly ?string $orderNumber = null,
        public readonly ?string $code = null,
        public readonly bool $changed = false,
        public readonly bool $waybillFilled = false,
        public readonly ?string $host = null,
        public readonly ?string $previousCode = null,
    ) {
        if ((StatusRefreshOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused refresh carries a refusal reason, and it always does.');
        }
        $failed = \in_array($outcome, [StatusRefreshOutcome::NotFound, StatusRefreshOutcome::OrderMismatch, StatusRefreshOutcome::Failed], true);
        if ($failed !== (null !== $failure)) {
            throw new \InvalidArgumentException('Only a failed refresh carries a failure, and it always does.');
        }
        if (StatusRefreshOutcome::Refreshed !== $outcome && (null !== $code || $changed || $waybillFilled || null !== $previousCode)) {
            throw new \InvalidArgumentException('Only a successful refresh carries a status.');
        }
    }

    /** A refusal before anything was called or recorded. */
    public static function refused(StatusRefreshRefusal $refusal, string $correlationId, ?ApiEnvironment $environment = null, ?string $host = null): self
    {
        return new self(StatusRefreshOutcome::Refused, $correlationId, $refusal, environment: $environment, host: $host);
    }

    /**
     * The status read, Unknown for a code the plugin does not know or no code.
     */
    public function status(): PolkurierOrderStatus
    {
        return PolkurierOrderStatus::fromCode($this->code);
    }
}
