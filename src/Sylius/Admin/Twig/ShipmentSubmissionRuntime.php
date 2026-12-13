<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailStore;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailRecord;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionLookup;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\ShipmentSubmissionView;
use Psr\Clock\ClockInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Lookup of a shipment's submission for the compact block of the admin order page (R6).
 *
 * Unlike the draft gate it does not look at the Sylius shipment state: once an order was sent, the
 * answer must stay visible however the shipment moves on. One query per shipment and request (memoized,
 * misses included, one lookup serves the view and the blocked flag, cleared on kernel.reset), plus one for the shipment's
 * live detached orders (ADR-0024) through DetachedOrdersProvider. Reads only, never the API. The view carries no attempts:
 * the block shows state and numbers, the full page loads the history. The full page also asks for the customer status
 * e-mails of its Polkurier order (ADR-0027 K16): one query, no address.
 *
 * @internal
 */
final class ShipmentSubmissionRuntime implements RuntimeExtensionInterface, ResetInterface
{
    /** @var array<int, SubmissionLookup> */
    private array $memo = [];

    public function __construct(
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ClockInterface $clock,
        private readonly ?DetachedOrdersProvider $detachedOrders = null,
        private readonly ?StatusEmailStore $statusEmails = null,
    ) {
    }

    /**
     * The submission of a shipment, for the shipment row of the admin order page.
     *
     * @param mixed $shipment shipment rendered by the page; anything but a persisted Core shipment yields null
     *
     * @return ShipmentSubmissionView|null null when nothing was sent for the shipment (it is a draft or has no row)
     */
    public function submissionOf(mixed $shipment): ?ShipmentSubmissionView
    {
        $record = $this->lookupOf($shipment)?->record;

        return null === $record ? null : ShipmentSubmissionView::of($record, [], $this->clock->now());
    }

    /**
     * Whether the shipment has an active row past draft that cannot be read (R6 S3, E10), so the order page
     * shows a "blocked" badge instead of an empty draft.
     *
     * @param mixed $shipment shipment rendered by the page; anything but a persisted Core shipment yields false
     */
    public function isBlocked(mixed $shipment): bool
    {
        return $this->lookupOf($shipment)?->blocked ?? false;
    }

    /**
     * The live detached orders of a shipment (ADR-0024), oldest first, for the shipment row of the admin order page, so
     * every live order of the shipment shows with its label button. One indexed query per shipment and request
     * (DetachedOrdersProvider memo, shared with the draft source).
     *
     * @param mixed $shipment shipment rendered by the page; anything but a persisted Core shipment yields []
     *
     * @return list<ShipmentSubmissionView>
     */
    public function detachedOrdersOf(mixed $shipment): array
    {
        if (null === $this->detachedOrders || !$shipment instanceof ShipmentInterface || !is_int($id = $shipment->getId())) {
            return [];
        }
        $now = $this->clock->now();

        return array_map(
            static fn (ShipmentRecord $order): ShipmentSubmissionView => ShipmentSubmissionView::of($order, [], $now),
            $this->detachedOrders->of($id)->orders,
        );
    }

    /**
     * The customer status e-mails of one Polkurier order (ADR-0027 K16), for the "customer notified" line of the status
     * card. One indexed query; the entries carry no address and no content.
     *
     * @param mixed $externalOrderId attempt marker of the Polkurier order; anything but a non-empty string yields []
     *
     * @return list<StatusEmailRecord> oldest first
     */
    public function statusEmailsOf(mixed $externalOrderId): array
    {
        if (null === $this->statusEmails || !is_string($externalOrderId) || '' === $externalOrderId) {
            return [];
        }

        return $this->statusEmails->recordsOf([$externalOrderId])[$externalOrderId] ?? [];
    }

    private function lookupOf(mixed $shipment): ?SubmissionLookup
    {
        if (!$shipment instanceof ShipmentInterface || !is_int($id = $shipment->getId())) {
            return null;
        }

        return $this->memo[$id] ??= $this->submissions->lookup($id);
    }

    public function reset(): void
    {
        $this->memo = [];
    }
}
