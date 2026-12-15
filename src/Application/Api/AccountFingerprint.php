<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * The one place that derives the opaque identity of a Polkurier account from an API profile.
 *
 * Input is environment, API URL (without trailing slash) and login, optionally followed by further parts;
 * never the token, so rotating it keeps the identity. The result is a SHA-256 hex digest that contains no login.
 *
 * The part-less value is PERSISTED: `polkurier_shipment_attempt.account_key`, bank account verification rows,
 * the ConfirmationTarget in open confirmation forms, the SendVerificationCode lock name and rate-limiter keys.
 * It also feeds PSR-6 keys (carrier catalog snapshots, map tokens, pickup lookups and windows). Changing the
 * algorithm or the inputs cuts existing orders off cancel/label/status/reconcile (RecordedProfileGuard) and
 * drops the caches, so any change (e.g. HMAC) needs a migration or a dual comparison.
 *
 * VerificationFlow::accountFingerprint() is a different value (account plus bank account number).
 *
 * @internal
 */
final class AccountFingerprint
{
    private function __construct()
    {
    }

    /**
     * @param list<string> $parts further key parts hashed together with the account (none for the plain account identity)
     *
     * @return string 64 lowercase hex characters
     */
    public static function of(ApiProfile $profile, array $parts = []): string
    {
        return hash('sha256', implode("\0", [$profile->getEnvironment()->value, $profile->getApiUrl(), $profile->getLogin(), ...$parts]));
    }
}
