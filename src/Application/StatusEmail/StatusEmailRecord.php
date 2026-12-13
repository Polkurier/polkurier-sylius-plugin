<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\StatusEmail;

use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * One entry of the customer status e-mail log as the admin's "customer notified" line shows it (ADR-0027 K16).
 *
 * Read model of StatusEmailStore::recordsOf(). It holds no address and no content, only what was done and when.
 *
 * @internal
 */
final class StatusEmailRecord
{
    /**
     * @param string                  $externalOrderId Polkurier order the e-mail was about
     * @param PolkurierOrderStatus    $status          status the e-mail was about
     * @param StatusEmailState        $state           outcome so far
     * @param int                     $attempts        sends made
     * @param \DateTimeImmutable      $createdAt       first claim
     * @param \DateTimeImmutable|null $finishedAt      last outcome; null while Sending
     */
    public function __construct(
        public readonly string $externalOrderId,
        public readonly PolkurierOrderStatus $status,
        public readonly StatusEmailState $state,
        public readonly int $attempts,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $finishedAt,
    ) {
    }
}
