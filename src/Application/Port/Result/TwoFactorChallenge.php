<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * A two-factor token registered for the `CHANGE_BANK_ACCOUNT_NUMBER` namespace (ADR-0021 W3).
 *
 * The id is what `save_bank_account` sends as `two_factor_token`: never logged or rendered. The token lives three
 * minutes; a resend does not extend it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class TwoFactorChallenge
{
    /**
     * @param string             $id              token id from the API
     * @param \DateTimeImmutable $expiresAt       when the token stops accepting codes
     * @param string|null        $transportMethod how the code was sent (SMS, authenticator app), as reported; display only
     */
    public function __construct(
        #[\SensitiveParameter]
        public readonly string $id,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly ?string $transportMethod = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['id' => '***', 'expiresAt' => $this->expiresAt, 'transportMethod' => $this->transportMethod];
    }
}
