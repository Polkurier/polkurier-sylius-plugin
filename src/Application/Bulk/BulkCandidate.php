<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

/**
 * Classification of one shipment row of the bulk review page: its kind plus the draft findings to show.
 *
 * Produced by BulkCandidateRule and consumed by the review page and the bulk run policy. Findings are
 * `path:code` strings (e.g. `recipient.phone:required`), the same identifiers Problem exposes, never values,
 * so they are safe for logs and translated by the view. Empty for rows without a draft.
 *
 * @internal
 */
final readonly class BulkCandidate
{
    /**
     * @param list<string> $errors   `path:code` of the draft errors
     * @param list<string> $warnings `path:code` of the draft warnings
     */
    public function __construct(
        public BulkCandidateKind $kind,
        public array $errors = [],
        public array $warnings = [],
    ) {
    }
}
