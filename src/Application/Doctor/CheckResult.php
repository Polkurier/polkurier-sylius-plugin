<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * One line of the diagnostics report: a stable check id, a status and a short English message.
 *
 * The message is built by the checks from non-secret facts only (modes, hosts, adapter class names, counts); it never
 * carries a token, login, encryption key or account key, so it can be printed on the console and rendered on the dashboard.
 *
 * @internal
 */
final readonly class CheckResult
{
    /**
     * @param string      $id      stable identifier, e.g. "transport.mode" or "channel.shop_pl"; safe to assert on in tests
     * @param CheckStatus $status  outcome of the check
     * @param string      $message short English description of what was found and, for a problem, what to do
     */
    public function __construct(
        public string $id,
        public CheckStatus $status,
        public string $message,
    ) {
    }
}
