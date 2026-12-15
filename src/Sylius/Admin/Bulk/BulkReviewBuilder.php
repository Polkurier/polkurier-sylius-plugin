<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Bulk\BulkCandidate;
use Polkurier\SyliusPlugin\Application\Bulk\BulkCandidateKind;
use Polkurier\SyliusPlugin\Application\Bulk\BulkCandidateRule;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Submission\ConfirmationTarget;
use Polkurier\SyliusPlugin\Application\Submission\RequestSnapshot;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;

/**
 * Builds what the bulk shipping page shows for a selection (ADR-0028 K5-K8, K13, K14), without calling the API or
 * writing anything (invariant 1).
 *
 * Sylius admin service between BulkSelectionLoader and the bulk page and create POST. For every shipment of the
 * selection (orders mode) it builds the draft only when the row is still a draft and the Sylius states allow it
 * (ShipmentDraftProvider, the same draft the single confirm page shows), classifies the row with BulkCandidateRule, and
 * for a selectable row computes the request fingerprint (RequestSnapshot) and the account target key
 * (ConfirmationTarget) exactly as ConfirmCreateShipmentAction does, plus a short request summary without recipient
 * names or addresses. Rows are grouped per channel, each with its active environment and account for the banner
 * (K13). The combined label groups come from BulkLabelGroups. Profiles are read from local configuration once per
 * channel; pickup windows are never fetched.
 *
 * @internal
 */
final class BulkReviewBuilder
{
    private readonly BulkCandidateRule $rule;

    /**
     * @param string $transport     `polkurier_sylius.transport`
     * @param bool   $createEnabled `polkurier_sylius.order_submission.enabled`
     */
    public function __construct(
        private readonly ShipmentDraftProvider $drafts,
        private readonly ApiProfileProvider $profiles,
        private readonly BulkLabelGroups $labelGroups,
        private readonly string $transport,
        private readonly bool $createEnabled,
    ) {
        $this->rule = new BulkCandidateRule();
    }

    /**
     * The review of a loaded selection.
     *
     * @param BulkSelection  $selection  a selection without refusal (a refused one gives an empty review)
     * @param list<int>|null $preselect  shipments to tick instead of the Ready rows ("send the rest", K4); only
     *                                   selectable rows are ever ticked
     *
     * @return BulkReview channel sections (orders mode only), label and protocol groups and excluded label orders
     */
    public function build(BulkSelection $selection, ?array $preselect = null): BulkReview
    {
        $sections = $selection->isLabelsMode() || null !== $selection->refusal ? [] : $this->sections($selection, $preselect);
        $labels = null === $selection->refusal ? $this->labelGroups->of($selection) : ['groups' => [], 'excluded' => [], 'protocolGroups' => []];

        return new BulkReview($selection, $sections, $labels['groups'], $labels['excluded'], $this->createEnabled, $labels['protocolGroups']);
    }

    /**
     * @param list<int>|null $preselect
     *
     * @return list<BulkChannelSection>
     */
    private function sections(BulkSelection $selection, ?array $preselect): array
    {
        $simulated = ApiTransport::isSimulated($this->transport);
        $preselected = null === $preselect ? null : array_flip($preselect);
        /** @var array<string, array{name: string, environment: ApiEnvironment|null, target: string, rows: list<BulkReviewRow>}> $channels */
        $channels = [];

        foreach ($selection->shipments as $selected) {
            $code = $selected->channelCode;
            if (!isset($channels[$code])) {
                $environment = $this->environment($code);
                $channels[$code] = [
                    'name' => $selected->shipment->getOrder()?->getChannel()?->getName() ?? $code,
                    'environment' => $environment,
                    'target' => $this->target($code, $environment, $simulated),
                    'rows' => [],
                ];
            }

            $channels[$code]['rows'][] = $this->row($selected, $channels[$code]['target'], $preselected);
        }

        $sections = [];
        foreach ($channels as $code => $channel) {
            $sections[] = new BulkChannelSection((string) $code, $channel['name'], $channel['environment'], $simulated, $channel['target'], $channel['rows']);
        }

        return $sections;
    }

    /**
     * @param array<int, int>|null $preselected
     */
    private function row(BulkSelectedShipment $selected, string $target, ?array $preselected): BulkReviewRow
    {
        $eligibility = ShipmentDraftPageRenderer::eligibility($selected->shipment);
        $draft = null === $selected->activeState && $eligibility->isOpen() ? $this->draft($selected) : null;
        $candidate = $this->rule->classify($draft, $eligibility, $selected->activeState, $selected->liveDetached);

        $fingerprint = null;
        if (null !== $draft && $candidate->kind->isSelectable()) {
            try {
                $fingerprint = RequestSnapshot::fingerprint($draft->request);
            } catch (\JsonException) {
                $candidate = new BulkCandidate(BulkCandidateKind::NotApplicable, $candidate->errors, $candidate->warnings);
            }
        }
        $selectable = null !== $fingerprint && $this->createEnabled;
        $preselect = $selectable && (null === $preselected ? $candidate->kind->isPreselected() : isset($preselected[$selected->shipmentId]));

        return new BulkReviewRow(
            $selected->shipmentId,
            $selected->orderId,
            $selected->orderNumber,
            $selected->channelCode,
            $candidate,
            self::kindName($candidate->kind),
            [...self::problems($candidate->errors, true), ...self::problems($candidate->warnings, false)],
            $selectable ? $fingerprint : null,
            $target,
            null === $draft ? null : BulkRequestSummary::of($draft),
            null !== $draft?->request->getCashOnDelivery(),
            $preselect,
        );
    }

    /** The draft of a row, or null when the shipment cannot be turned into one (the row is then "not applicable"). */
    private function draft(BulkSelectedShipment $selected): ?ShipmentDraft
    {
        try {
            return $this->drafts->forShipment($selected->shipment);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** Active environment of the channel for the banner; null when the channel is not configured. */
    private function environment(string $channelCode): ?ApiEnvironment
    {
        try {
            return $this->profiles->getActiveEnvironment($channelCode);
        } catch (PolkurierApiException) {
            return null;
        }
    }

    /**
     * ConfirmationTarget key of the channel's account, as ConfirmCreateShipmentAction computes it; '' when the profile
     * cannot be resolved, in which case CreateShipment refuses the row as a configuration failure.
     */
    private function target(string $channelCode, ?ApiEnvironment $environment, bool $simulated): string
    {
        if (null === $environment) {
            return '';
        }

        try {
            return ConfirmationTarget::key($this->profiles->getProfile($channelCode, $environment), $simulated);
        } catch (PolkurierApiException) {
            return '';
        }
    }

    /** snake_case name of a kind, e.g. `ready_with_warnings`, used in translation keys and data attributes. */
    public static function kindName(BulkCandidateKind $kind): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $kind->name));
    }

    /**
     * Splits `path:code` findings for display; `label_path` drops parcel indexes (`packs[1].weight` → `packs.weight`).
     *
     * @param list<string> $findings
     *
     * @return list<array{path: string, label_path: string, code: string, error: bool}>
     */
    private static function problems(array $findings, bool $error): array
    {
        $problems = [];
        foreach ($findings as $finding) {
            $separator = strrpos($finding, ':');
            $path = false === $separator ? $finding : substr($finding, 0, $separator);
            $code = false === $separator ? '' : substr($finding, $separator + 1);
            $problems[] = [
                'path' => $path,
                'label_path' => (string) preg_replace('/\[\d+\]/', '', $path),
                'code' => $code,
                'error' => $error,
            ];
        }

        return $problems;
    }
}
