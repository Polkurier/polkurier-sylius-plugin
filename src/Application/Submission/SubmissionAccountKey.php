<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\AccountFingerprint;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Fingerprint of the Polkurier account an attempt went to (R6 S3, decision E8).
 *
 * Stored with every `create_order` and `get_orders` attempt so that a reconciliation run against another
 * account (the channel's login changed after the order was sent) is refused instead of reporting "not found".
 * The value is AccountFingerprint::of() (SHA-256 of environment, API URL and login; never the token).
 *
 * @internal
 */
final class SubmissionAccountKey
{
    private function __construct()
    {
    }

    /** 64 lowercase hex characters. */
    public static function of(ApiProfile $profile): string
    {
        return AccountFingerprint::of($profile);
    }
}
