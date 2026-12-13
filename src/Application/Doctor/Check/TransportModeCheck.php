<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;

/**
 * Reports the active transport (`polkurier_sylius.transport`) and, for http, whether creating orders is switched on.
 *
 * Mock is the safe default and is reported as ok (it simulates every call); http with `order_submission.enabled` set to
 * false (switched off on purpose, the default is true) is a warning because the plugin can read from the API but
 * refuses to create Zlecenia. Http with submission switched on stays ok (it is the intended production state), but its
 * message says explicitly that creating an order sends a real one, so an installation moved off mock cannot miss it.
 *
 * @internal
 */
final class TransportModeCheck implements DiagnosticCheck
{
    public const ID = 'transport.mode';

    /**
     * @param string $transport           `mock` or `http`
     * @param bool   $orderSubmissionEnabled resolved `order_submission.enabled` (always true under mock)
     */
    public function __construct(
        private readonly string $transport,
        private readonly bool $orderSubmissionEnabled,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        if (ApiTransport::isSimulated($this->transport)) {
            return [new CheckResult(self::ID, CheckStatus::Ok, 'Mock transport: no call reaches the Polkurier API; shipments are simulated.')];
        }
        if (!$this->orderSubmissionEnabled) {
            return [new CheckResult(self::ID, CheckStatus::Warning, 'Http transport, but order_submission.enabled is false: creating Polkurier orders is blocked.')];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, 'Http transport with order_submission.enabled: the "Create order" action sends real Polkurier orders to each channel\'s active environment (in production they are paid and dispatched).')];
    }
}
