<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationFlow;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationStepReport;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubject;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;

/**
 * The three steps of the payout account verification as the admin actions call them (ADR-0021 W3).
 *
 * A narrow seam between the controllers and the final use cases (BeginBankAccountVerification,
 * SendVerificationCode, ConfirmBankAccountVerification), so the actions can be tested without the API ports behind
 * them. UseCaseVerificationSteps is the only production implementation.
 *
 * @internal
 */
interface VerificationSteps
{
    /**
     * Starts a verification for the payout account of a shipment refused with BANK_ACCOUNT_NOT_VERIFIED.
     *
     * @param VerificationSubject   $subject     shipment or local bank account the verification belongs to
     * @param string                $channelCode channel of the order; its active Polkurier account is used
     * @param PayoutAccount         $account     payout account of the draft, rebuilt from the order
     * @param VerificationFlow|null $current     flow from the session, resumed when it matches; null when there is none
     */
    public function begin(VerificationSubject $subject, string $channelCode, PayoutAccount $account, ?VerificationFlow $current): VerificationStepReport;

    /**
     * Sends (or sends again) the two-factor code once the statement is accepted.
     *
     * @param VerificationFlow|null $flow              flow from the session; null is refused by the use case
     * @param string                $channelCode       channel of the order
     * @param PayoutAccount         $account           payout account of the draft
     * @param bool                  $statementAccepted whether the admin ticked the statement
     * @param bool                  $resend            whether the admin asked to resend the open token's code
     */
    public function send(?VerificationFlow $flow, string $channelCode, PayoutAccount $account, bool $statementAccepted, bool $resend): VerificationStepReport;

    /**
     * Submits the statement with the two-factor code (and the PIN when the account needs it).
     *
     * @param VerificationSubject   $subject     shipment or local bank account the verification belongs to
     * @param VerificationFlow|null $flow        flow from the session; null is refused by the use case
     * @param string                $channelCode channel of the order
     * @param PayoutAccount         $account     payout account of the draft
     * @param string                $code        two-factor code as typed; never stored or logged
     * @param string|null           $pin         bank account PIN as typed, null when empty; never stored or logged
     * @param int|null              $adminUserId admin who submits the statement
     */
    public function confirm(VerificationSubject $subject, ?VerificationFlow $flow, string $channelCode, PayoutAccount $account, #[\SensitiveParameter] string $code, #[\SensitiveParameter] ?string $pin, ?int $adminUserId): VerificationStepReport;
}
