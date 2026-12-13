<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\BankAccountSignal;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\BankAccountVerificationAttempt;

/**
 * Reads and writes the payout account verification trail of a shipment in `polkurier_shipment_attempt` (ADR-0021 W3).
 *
 * No table of its own: the latest bank-account refusal of `create_order` is read from the attempt rows, and every
 * `save_bank_account` call of the verification is recorded there as a `verify_bank_account` row (who, when, result),
 * which also shows it in the operation log. Neither numbers nor masks are stored.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface BankAccountVerificationStore
{
    /**
     * The latest create_order attempt or successful verification of the shipment, read as a signal for the draft page.
     *
     * @return BankAccountSignal|null null when the latest such row is not a bank-account refusal or verification
     */
    public function latestSignal(int $shipmentId): ?BankAccountSignal;

    /**
     * Records one `save_bank_account` call of the verification as a `verify_bank_account` attempt row.
     */
    public function record(int $shipmentId, BankAccountVerificationAttempt $attempt): void;
}
