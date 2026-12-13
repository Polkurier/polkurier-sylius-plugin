<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Application\Bulk\BulkCandidate;

/**
 * One shipment row of the bulk page's create section (ADR-0028 K5-K8): its candidate kind and findings, and for a
 * sendable draft the request fingerprint, the account target key and the request summary the admin confirms.
 *
 * Built by BulkReviewBuilder; the template renders a checkbox for selectable rows only, the POST action trusts no
 * posted value but compares fingerprint and target inside CreateShipment.
 *
 * @internal
 */
final readonly class BulkReviewRow
{
    /**
     * @param int                                                                $shipmentId     Sylius shipment id
     * @param int                                                                $orderId        Sylius order id
     * @param string                                                             $orderNumber    Sylius order number
     * @param string                                                             $channelCode    channel of the order
     * @param BulkCandidate                                                      $candidate      kind and draft findings
     * @param string                                                             $kind           snake_case name of the kind, for the template
     * @param list<array{path: string, label_path: string, code: string, error: bool}> $problems draft findings split for display
     * @param string|null                                                        $fingerprint    RequestSnapshot::fingerprint() of the request; null when not sendable
     * @param string                                                             $target         ConfirmationTarget::key() of the channel's account; '' when unresolved
     * @param BulkRequestSummary|null                                            $summary        request summary; null without a draft
     * @param bool                                                               $cashOnDelivery the request carries cash on delivery
     * @param bool                                                               $preselected    ticked by default
     */
    public function __construct(
        public int $shipmentId,
        public int $orderId,
        public string $orderNumber,
        public string $channelCode,
        public BulkCandidate $candidate,
        public string $kind,
        public array $problems,
        public ?string $fingerprint,
        public string $target,
        public ?BulkRequestSummary $summary,
        public bool $cashOnDelivery,
        public bool $preselected,
    ) {
    }

    /** Whether the admin may tick the row: a selectable kind with a computed fingerprint. */
    public function isSelectable(): bool
    {
        return $this->candidate->kind->isSelectable() && null !== $this->fingerprint;
    }
}
