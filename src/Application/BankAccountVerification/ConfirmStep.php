<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Values ConfirmBankAccountVerification carries unchanged from its checks into the save, the control read and the
 * recording of the attempt (audit QUAL-16: those private methods took 11-12 parameters).
 *
 * Application layer, used only by ConfirmBankAccountVerification. The SMS code, the PIN and the challenge id are
 * deliberately not part of it: they stay separate #[\SensitiveParameter] arguments so they never end up in a
 * value that could be dumped, logged or put in an exception. The log context is not here either, because the
 * steps extend it.
 *
 * @internal
 */
final readonly class ConfirmStep
{
    /**
     * @param VerificationSubject $subject     shipment or local bank account being verified
     * @param VerificationFlow    $flow        flow from the admin session, as it was when the step started
     * @param ApiProfile          $profile     active profile of the order's channel
     * @param string              $accountKey  SubmissionAccountKey of the profile (the Polkurier account)
     * @param ApiEnvironment      $environment environment the profile belongs to
     * @param PayoutAccount       $account     the draft's COD payout account
     * @param int|null            $adminUserId admin who submitted the statement, recorded with the attempt
     */
    public function __construct(
        public VerificationSubject $subject,
        public VerificationFlow $flow,
        public ApiProfile $profile,
        public string $accountKey,
        public ApiEnvironment $environment,
        public PayoutAccount $account,
        public ?int $adminUserId,
    ) {
    }
}
