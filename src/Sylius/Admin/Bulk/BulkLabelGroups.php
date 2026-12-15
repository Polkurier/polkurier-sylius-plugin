<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Bulk\BulkLiveOrder;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Application\Submission\ConfirmationTarget;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * Groups the created orders of a bulk selection into combined label groups, one per Polkurier account (ADR-0028 K14,
 * K15, invariants 5 and 6).
 *
 * Sylius admin helper of BulkReviewBuilder. An order joins a group when it is a live `created` order (slot or detached)
 * with an order number, at least one waybill, no Polkurier status `A` and the transport of the installation, the same
 * local checks FetchLabelBundle applies; any other order the admin ticked (labels mode) or that is `created` but fails
 * a check is listed as excluded with a reason, never dropped silently. The account of an order is the
 * ConfirmationTarget key of its channel's profile for the recorded environment, read from local configuration only
 * (memoised per channel and environment); orders of several channels sharing one account land in one group. Label
 * groups larger than `bulk.label_group_size` (capped by `bulk.max_shipments`) are split into parts; the combined
 * handover protocol groups (R7b-P2, FetchProtocolBundle) hold the same orders, split by `bulk.max_shipments` only.
 *
 * The grouping is an approximation of the account check in FetchLabelBundle: it is computed from the channel's local
 * configuration, without reading the `create_order` attempt (no SQL), so it equals FetchLabelBundle's split as long as
 * the channel profile still matches the attempt. After the channel's login or API URL changes, the UI may still show an
 * order in a group, but FetchLabelBundle refuses the whole bundle and names the shipment.
 *
 * @internal
 */
final class BulkLabelGroups
{
    /**
     * @param bool $simulated    whether the transport is `mock`
     * @param int  $maxShipments `polkurier_sylius.bulk.max_shipments`: upper bound of the group size
     * @param int  $groupSize    `polkurier_sylius.bulk.label_group_size`: orders one combined label carries at most (capped by `$maxShipments`)
     */
    public function __construct(
        private readonly ApiProfileProvider $profiles,
        private readonly bool $simulated,
        private readonly int $maxShipments,
        private readonly int $groupSize,
    ) {
    }

    /**
     * Label groups, protocol groups and excluded orders of the selection.
     *
     * The protocol groups (R7b-P2) hold the same orders per account, split by `bulk.max_shipments` only: the service
     * groups a protocol by carrier and sender itself, so a split by `bulk.label_group_size` would tear those lists.
     *
     * @param BulkSelection $selection loaded selection
     *
     * @return array{groups: list<BulkLabelGroup>, excluded: list<BulkLabelOrder>, protocolGroups: list<BulkLabelGroup>}
     */
    public function of(BulkSelection $selection): array
    {
        /** @var array<string, array{environment: ApiEnvironment, channels: array<string, true>, orders: list<BulkLabelOrder>}> $groups */
        $groups = [];
        $excluded = [];
        $accounts = [];

        foreach ($selection->shipments as $shipment) {
            $ticked = null === $shipment->labelRowIds ? null : array_flip($shipment->labelRowIds);
            $seen = [];
            foreach ($shipment->orders as $row) {
                if (null !== $ticked && !isset($ticked[$row->rowId])) {
                    continue;
                }
                $seen[$row->rowId] = true;
                $reason = $this->reason($row);
                if (null === $ticked && 'not_created' === $reason) {
                    // Orders mode: rows still in flight are explained by the create part's kind badge.
                    continue;
                }
                $order = new BulkLabelOrder(
                    $shipment->shipmentId,
                    $shipment->orderNumber,
                    $shipment->channelCode,
                    $row->externalOrderId,
                    $row->orderNumber,
                    $row->waybillCount,
                    !$row->active,
                    $reason,
                );
                $environment = ApiEnvironment::tryFrom((string) $row->environment);
                if (null !== $reason || null === $environment) {
                    $excluded[] = $order;

                    continue;
                }

                $account = $accounts[$shipment->channelCode . "\0" . $environment->value] ??= $this->account($shipment->channelCode, $environment);
                $groups[$account] ??= ['environment' => $environment, 'channels' => [], 'orders' => []];
                $groups[$account]['channels'][$shipment->channelCode] = true;
                $groups[$account]['orders'][] = $order;
            }

            // Labels mode: a ticked row that is a draft or a cancelled (history) row is not live and was not read.
            foreach ($shipment->labelRowIds ?? [] as $rowId) {
                if (!isset($seen[$rowId])) {
                    $excluded[] = new BulkLabelOrder($shipment->shipmentId, $shipment->orderNumber, $shipment->channelCode, null, null, 0, false, 'not_created');
                }
            }
        }

        return [
            'groups' => $this->split($groups, min($this->groupSize, $this->maxShipments), ''),
            'excluded' => $excluded,
            'protocolGroups' => $this->split($groups, $this->maxShipments, 'p'),
        ];
    }

    /**
     * Splits the account groups into parts of at most $size orders.
     *
     * @param array<string, array{environment: ApiEnvironment, channels: array<string, true>, orders: list<BulkLabelOrder>}> $groups
     * @param string                                                                                                          $keyPrefix tells protocol keys from label keys
     *
     * @return list<BulkLabelGroup>
     */
    private function split(array $groups, int $size, string $keyPrefix): array
    {
        $result = [];
        foreach ($groups as $account => $group) {
            $chunks = array_chunk($group['orders'], max(1, $size));
            foreach ($chunks as $index => $orders) {
                $result[] = new BulkLabelGroup(
                    substr(hash('sha256', $account), 0, 12) . '-' . $keyPrefix . ($index + 1),
                    $group['environment'],
                    $this->simulated,
                    array_keys($group['channels']),
                    $orders,
                    $index + 1,
                    \count($chunks),
                );
            }
        }

        return $result;
    }

    /** Why the order cannot join a combined label, or null when it can (the local checks of FetchLabelBundle). */
    private function reason(BulkLiveOrder $row): ?string
    {
        return match (true) {
            ShipmentRecord::STATE_CREATED !== $row->state || null === $row->externalOrderId => 'not_created',
            null === ApiEnvironment::tryFrom((string) $row->environment) => 'unreadable',
            null === $row->orderNumber || 1 !== preg_match(SubmittedOrder::ORDER_NUMBER_PATTERN, $row->orderNumber) => 'no_number',
            0 === $row->waybillCount => 'no_waybill',
            PolkurierOrderStatus::Cancelled === PolkurierOrderStatus::fromCode($row->statusCode) => 'cancelled',
            $row->simulated !== $this->simulated => 'other_transport',
            default => null,
        };
    }

    /**
     * One value per Polkurier account: the ConfirmationTarget key of the channel's profile for the environment, or a
     * per-channel value when the profile cannot be resolved (FetchLabelBundle then reports the configuration problem).
     *
     * Only an approximation of FetchLabelBundle's check: it uses the channel's current local configuration and never
     * reads the `create_order` attempt (no SQL, memoised by the caller), so it may differ from the recorded account
     * after the channel's login or API URL changed; FetchLabelBundle decides and refuses such a bundle.
     */
    private function account(string $channelCode, ApiEnvironment $environment): string
    {
        try {
            return ConfirmationTarget::key($this->profiles->getProfile($channelCode, $environment), $this->simulated);
        } catch (PolkurierApiException) {
            return 'unresolved' . "\0" . $channelCode . "\0" . $environment->value;
        }
    }
}
