<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\BeginBankAccountVerification;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\ConfirmBankAccountVerification;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\SendVerificationCode;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationFlow;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationStepReport;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubject;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;

/**
 * VerificationSteps over the three application use cases of the payout account verification (ADR-0021 W3).
 *
 * Pure delegation: no checks, no session, no translation; those belong to the admin actions and the use cases.
 *
 * @internal
 */
final class UseCaseVerificationSteps implements VerificationSteps
{
    public function __construct(
        private readonly BeginBankAccountVerification $begin,
        private readonly SendVerificationCode $send,
        private readonly ConfirmBankAccountVerification $confirm,
    ) {
    }

    public function begin(VerificationSubject $subject, string $channelCode, PayoutAccount $account, ?VerificationFlow $current): VerificationStepReport
    {
        return ($this->begin)($subject, $channelCode, $account, $current);
    }

    public function send(?VerificationFlow $flow, string $channelCode, PayoutAccount $account, bool $statementAccepted, bool $resend): VerificationStepReport
    {
        return ($this->send)($flow, $channelCode, $account, $statementAccepted, $resend);
    }

    public function confirm(VerificationSubject $subject, ?VerificationFlow $flow, string $channelCode, PayoutAccount $account, #[\SensitiveParameter] string $code, #[\SensitiveParameter] ?string $pin, ?int $adminUserId): VerificationStepReport
    {
        return ($this->confirm)($subject, $flow, $channelCode, $account, $code, $pin, $adminUserId);
    }
}
