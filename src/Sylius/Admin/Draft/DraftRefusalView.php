<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Draft;

use Polkurier\SyliusPlugin\Application\Api\RefusalReason;

/**
 * What the draft page shows about the last Polkurier refusal of create_order (ADR-0029): the cleaned API text,
 * the recognised reason, the draft fields it is about, and when and under which correlation id it happened.
 *
 * Built by ShipmentDraftPageRenderer from the shipment row's refusal text and the latest settled create_order attempt;
 * the template prints the text with plain autoescaping only (it is the API's text, never a translation key) and
 * marks the fields listed in `fieldPaths`.
 *
 * @internal
 */
final class DraftRefusalView
{
    /**
     * @param string                  $text          cleaned API text of the refusal; printed escaped, never translated
     * @param RefusalReason|null      $reason        recognised reason, null for an unrecognised refusal text
     * @param list<string>            $fieldPaths    draft field paths the refusal is about (`recipient.postcode`)
     * @param \DateTimeImmutable|null $at            when the attempt was recorded, null when no attempt row was found
     * @param string|null             $correlationId correlation id of the attempt, also in the logs
     */
    public function __construct(
        public readonly string $text,
        public readonly ?RefusalReason $reason = null,
        public readonly array $fieldPaths = [],
        public readonly ?\DateTimeImmutable $at = null,
        public readonly ?string $correlationId = null,
    ) {
    }

    /**
     * Whether the refusal is about the given draft field.
     *
     * @param string $path draft field path, e.g. `recipient.postcode`
     */
    public function refuses(string $path): bool
    {
        return \in_array($path, $this->fieldPaths, true);
    }
}
