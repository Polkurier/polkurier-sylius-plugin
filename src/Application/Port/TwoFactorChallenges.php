<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\TwoFactorChallenge;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Port of the two-factor token calls for the `CHANGE_BANK_ACCOUNT_NUMBER` namespace (ADR-0021 W3).
 *
 * Every register() sends a code to the merchant (a real SMS) and opens a new token, so callers register only on an
 * explicit click and never on a page refresh. One request per call, never retried. The account is passed only for
 * the markers of the mock transport.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface TwoFactorChallenges
{
    /**
     * Opens a token and sends its code (`two_factor_token_register`).
     *
     * @throws PolkurierApiException a DefinitiveRefusalException for no phone, too many tokens or SMS temporarily
     *                               unavailable; otherwise categorized and sanitized
     */
    public function register(ApiProfile $profile, PayoutAccount $account, string $correlationId): TwoFactorChallenge;

    /**
     * Sends the code of an open token again (`two_factor_token_resend`); the token keeps its expiry.
     *
     * @throws PolkurierApiException categorized and sanitized
     */
    public function resend(ApiProfile $profile, PayoutAccount $account, #[\SensitiveParameter] string $challengeId, string $correlationId): TwoFactorChallenge;
}
