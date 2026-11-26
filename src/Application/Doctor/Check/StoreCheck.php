<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\Doctor\StoreClassifier;
use Polkurier\SyliusPlugin\Application\Doctor\StoreKind;

/**
 * Checks whether one lock store or cache pool used by the plugin is shared between application servers (ADR-0017 L-4).
 *
 * One instance per role (lock factory, rate-limit pool, checkout pool, carrier catalogue pool). On a single server a
 * local store is fine and reported as ok with a note; with $requireSharedStores a local store is an error and an unknown
 * one a warning, because rate-limit counters, circuit-breaker state and create locks would diverge between servers.
 * Without the flag an unknown adapter is reported as "unknown", never as shared.
 *
 * @internal
 */
final class StoreCheck implements DiagnosticCheck
{
    public function __construct(
        private readonly string $id,
        private readonly string $label,
        private readonly object $store,
        private readonly StoreClassifier $classifier,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $classification = $this->classifier->classify($this->store);
        $description = sprintf('%s: %s (%s).', $this->label, $classification->kind->value, $classification->describe());

        $result = match ($classification->kind) {
            StoreKind::Shared => new CheckResult($this->id, CheckStatus::Ok, $description),
            StoreKind::Local => $requireSharedStores
                ? new CheckResult($this->id, CheckStatus::Error, $description . ' Several application servers need a shared store.')
                : new CheckResult($this->id, CheckStatus::Ok, $description . ' Fine on a single server.'),
            StoreKind::Unknown => $requireSharedStores
                ? new CheckResult($this->id, CheckStatus::Warning, $description . ' Could not tell whether it is shared; verify it manually.')
                : new CheckResult($this->id, CheckStatus::Unknown, $description . ' Could not tell whether it is shared.'),
        };

        return [$result];
    }
}
