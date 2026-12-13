<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\DefinitiveRefusalException;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\TwoFactorChallenge;
use Polkurier\SyliusPlugin\Application\Port\TwoFactorChallenges;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Clock\ClockInterface;

/**
 * Two-factor tokens of the default `mock` transport: deterministic UUID-shaped id (as the real token id), no SMS, no network traffic.
 *
 * The token id derives from the correlation id and lives 180 seconds from the injected clock; the code that
 * MockBankAccountVerification accepts is `123456`. To exercise the paths on a dev installation, put one of these
 * markers (case-insensitive) in the payout account's name (ADR-0021):
 *
 *  - `[mock:no-phone]`   - DefinitiveRefusalException TWO_FACTOR_NO_VALID_SMS_PHONE_NUMBER_EXCEPTION;
 *  - `[mock:max-tokens]` - DefinitiveRefusalException TWO_FACTOR_MAX_TOKENS_EXCEEDED;
 *  - `[mock:expired]`    - the token is returned already expired (one second ago).
 *
 * resend() keeps the id and returns a fresh 180 seconds; the flow itself keeps the earlier expiry.
 *
 * Application-layer port adapter; collaborates with the verification use case and the clock.
 *
 * @internal
 */
final class MockTwoFactorChallenges implements TwoFactorChallenges
{
    public const MARKER_NO_PHONE = '[mock:no-phone]';

    public const MARKER_MAX_TOKENS = '[mock:max-tokens]';

    public const MARKER_EXPIRED = '[mock:expired]';

    private const LIFETIME_SECONDS = 180;

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function register(ApiProfile $profile, PayoutAccount $account, string $correlationId): TwoFactorChallenge
    {
        $name = strtolower($account->name);
        if (str_contains($name, self::MARKER_NO_PHONE)) {
            throw new DefinitiveRefusalException(ApiOperation::TwoFactorTokenRegister, true, $correlationId, 'TWO_FACTOR_NO_VALID_SMS_PHONE_NUMBER_EXCEPTION');
        }
        if (str_contains($name, self::MARKER_MAX_TOKENS)) {
            throw new DefinitiveRefusalException(ApiOperation::TwoFactorTokenRegister, true, $correlationId, 'TWO_FACTOR_MAX_TOKENS_EXCEEDED');
        }

        $expiresAt = str_contains($name, self::MARKER_EXPIRED)
            ? $this->clock->now()->modify('-1 second')
            : $this->clock->now()->modify('+' . self::LIFETIME_SECONDS . ' seconds');

        return new TwoFactorChallenge(self::idFor($correlationId), $expiresAt, 'SMS');
    }

    public function resend(ApiProfile $profile, PayoutAccount $account, #[\SensitiveParameter] string $challengeId, string $correlationId): TwoFactorChallenge
    {
        return new TwoFactorChallenge($challengeId, $this->clock->now()->modify('+' . self::LIFETIME_SECONDS . ' seconds'), 'SMS');
    }

    private static function idFor(string $correlationId): string
    {
        $hex = substr(hash('sha256', $correlationId), 0, 32);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
