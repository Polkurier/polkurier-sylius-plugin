<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * One offline configuration check run by RunDiagnostics.
 *
 * Implementations only read configuration and local state: no API call, no write, no secret in the result. A check may
 * return several results (e.g. one per channel).
 *
 * @internal
 */
interface DiagnosticCheck
{
    /**
     * @param bool $requireSharedStores true for multi-server deployments: a local lock or cache store is then an error
     *                                  and an unrecognised one a warning
     *
     * @return list<CheckResult>
     */
    public function run(bool $requireSharedStores): array;
}
