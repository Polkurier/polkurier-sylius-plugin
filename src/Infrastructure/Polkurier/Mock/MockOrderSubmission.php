<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\DefinitiveRefusalException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnknownApiErrorException;
use Polkurier\SyliusPlugin\Application\Api\Exception\ValidationFailedException;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\OrderSubmission;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionIdentity;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;

/**
 * `create_order` of the default `mock` transport: creates a deterministic fake order, no network traffic.
 *
 * The order number derives from the attempt's external order id, so the same attempt always yields
 * the same answer; there is one waybill (`MOCK` + 10 digits) and no tracking URL, prices follow
 * MockValuation and the result is flagged `simulated`. To exercise the failure paths on a dev
 * installation, put one of these markers (case-insensitive) in the parcel description (decision D12):
 *
 *  - `[mock:unknown]`  - TransportException (network) after "sending": outcome unknown;
 *  - `[mock:lost]`, `[mock:twins]`, `[mock:void]` - the same unknown outcome as `[mock:unknown]`; they differ
 *    only in what MockOrderQuery later finds (the order, two active orders, one cancelled order; E12);
 *  - `[mock:reject]`   - ValidationFailedException with VALIDATION_ERROR on `recipient.phone`: nothing stored;
 *  - `[mock:not-sent]` - TransportException before "sending": nothing left the process;
 *  - `[mock:bank-unverified]` - DefinitiveRefusalException BANK_ACCOUNT_NOT_VERIFIED (35) naming the request's
 *    masked COD account, if any: nothing stored (API 1.18.0, ADR-0021);
 *  - `[mock:bank-required]` - DefinitiveRefusalException BANK_ACCOUNT_REQUIRED (36): nothing stored;
 *  - `[mock:refuse-postcode]` - BusinessRejectionException with reason PostcodeUnknown for the request's recipient
 *    postcode, proven not stored, the API text built from the real template attached (ADR-0029);
 *  - `[mock:refuse-carrier]` - BusinessRejectionException without a reason and a fictitious carrier text attached:
 *    uncertain, the outcome of a carrier refusal that the API sends in the same no-code shape (ADR-0029);
 *  - `[mock:carrier-error]` - UnknownApiErrorException CARRIER_ERROR (42), a fictitious carrier text attached: nothing saved
 *    in Polkurier, carrier state unknown (K4 phase 1, assumed, ADR-0029); MockOrderQuery answers "not found" for it;
 *  - `[mock:outcome-unknown]` - UnknownApiErrorException ORDER_OUTCOME_UNKNOWN (43): the outcome is uncertain (K4, assumed);
 *  - `[mock:reject-address]` - ValidationFailedException VALIDATION_ERROR (26) on `recipient.postcode` with reason
 *    PostcodeUnknown and the template text attached: the K4 shape of an address refusal, nothing stored (assumed);
 *  - `[mock:no-funds]`, `[mock:no-carrier]`, `[mock:no-valuation]`, `[mock:no-multipickup]`, `[mock:cod-only]`,
 *    `[mock:forbidden]` - DefinitiveRefusalException with the K4 phase 2 code (44, 45, 46, 47, 48, FORBIDDEN 403) and
 *    its reason, a fictitious text attached: nothing stored (API 1.19.0, assumed, ADR-0029);
 *  - `[mock:no-weekend]` - DefinitiveRefusalException ADDITIONAL_SERVICE_UNAVAILABLE (23) with its reason: weekend
 *    delivery unavailable, nothing stored (verified on API 1.18.0);
 *  - `[mock:label-delayed]` - the order is created, but without a waybill (delayed label); MockOrderQuery's status
 *    sync answers the waybill later (R8 S4).
 *
 * Application-layer port adapter; collaborates with the create-shipment use case, and MockOrderQuery shares
 * its markers and order numbers.
 *
 * @internal
 */
final class MockOrderSubmission implements OrderSubmission
{
    public const MARKER_UNKNOWN = '[mock:unknown]';

    public const MARKER_LOST = '[mock:lost]';

    public const MARKER_TWINS = '[mock:twins]';

    public const MARKER_VOID = '[mock:void]';

    public const MARKER_REJECT = '[mock:reject]';

    public const MARKER_NOT_SENT = '[mock:not-sent]';

    public const MARKER_LABEL_DELAYED = '[mock:label-delayed]';

    public const MARKER_BANK_UNVERIFIED = '[mock:bank-unverified]';

    public const MARKER_BANK_REQUIRED = '[mock:bank-required]';

    public const MARKER_REFUSE_POSTCODE = '[mock:refuse-postcode]';

    public const MARKER_REFUSE_CARRIER = '[mock:refuse-carrier]';

    public const MARKER_CARRIER_ERROR = '[mock:carrier-error]';

    public const MARKER_OUTCOME_UNKNOWN = '[mock:outcome-unknown]';

    public const MARKER_REJECT_ADDRESS = '[mock:reject-address]';

    /**
     * Definitive refusal markers with a code (ADR-0029): K4 phase 2 (assumed) and weekend delivery 23 (verified);
     * marker => [error_code, status_code, reason, fictitious API text].
     *
     * @var array<string, array{string, int, RefusalReason, string}>
     */
    public const PHASE_TWO_REFUSALS = [
        '[mock:no-funds]' => ['INSUFFICIENT_FUNDS', 44, RefusalReason::InsufficientFunds, 'Brak wystarczających środków na koncie (symulacja).'],
        '[mock:no-carrier]' => ['CARRIER_UNAVAILABLE', 45, RefusalReason::CarrierUnavailable, 'Przewoźnik niedostępny dla konta (symulacja).'],
        '[mock:no-valuation]' => ['ORDER_VALUATION_FAILED', 46, RefusalReason::OrderValuationFailed, 'Nie udało się wycenić przesyłki (symulacja).'],
        '[mock:no-multipickup]' => ['MULTI_PICKUP_UNAVAILABLE', 47, RefusalReason::MultiPickupUnavailable, 'Wielokrotny podjazd niedostępny (symulacja).'],
        '[mock:cod-only]' => ['COD_REQUIRED', 48, RefusalReason::CodRequired, 'Konto obsługuje tylko przesyłki pobraniowe (symulacja).'],
        '[mock:forbidden]' => ['FORBIDDEN', 403, RefusalReason::AccountBlocked, 'Konto zablokowane (symulacja).'],
        '[mock:no-weekend]' => ['ADDITIONAL_SERVICE_UNAVAILABLE', 23, RefusalReason::AdditionalServiceUnavailable, 'Usługa dodatkowa "Dostawa weekendowa" jest niedostępna [WEEK_COLLECTION] (symulacja).'],
    ];

    /**
     * The order number the mock assigns to an attempt, so MockOrderQuery can "find" the order it never confirmed.
     *
     * @param SubmissionIdentity $identity the attempt's external id pair
     * @param int                $position 1 for the order itself; 2 and up give further distinct numbers (twins)
     */
    public static function orderNumberFor(SubmissionIdentity $identity, int $position = 1): string
    {
        return sprintf('9%08d-%d', self::hashOf($identity) % 100_000_000, $position);
    }

    /** The waybill the mock assigns to an attempt (`MOCK` + 10 digits); position as in orderNumberFor(). */
    public static function waybillFor(SubmissionIdentity $identity, int $position = 1): string
    {
        return sprintf('MOCK%010d', self::hashOf($identity) + $position - 1);
    }

    private static function hashOf(SubmissionIdentity $identity): int
    {
        return crc32($identity->orderId);
    }

    public function submit(ApiProfile $profile, ShipmentRequest $request, SubmissionIdentity $identity, string $correlationId): SubmittedOrder
    {
        $description = strtolower($request->getDescription());

        if (str_contains($description, self::MARKER_NOT_SENT)) {
            throw new TransportException(ApiOperation::CreateOrder, false, $correlationId, TransportFailureKind::Network);
        }
        foreach ([self::MARKER_UNKNOWN, self::MARKER_LOST, self::MARKER_TWINS, self::MARKER_VOID] as $unknownMarker) {
            if (str_contains($description, $unknownMarker)) {
                throw new TransportException(ApiOperation::CreateOrder, true, $correlationId, TransportFailureKind::Network);
            }
        }
        if (str_contains($description, self::MARKER_REJECT)) {
            throw new ValidationFailedException(
                ApiOperation::CreateOrder,
                true,
                $correlationId,
                ValidationFailedException::NOTHING_STORED_ERROR_CODE,
                fieldPaths: ['recipient.phone'],
            );
        }

        if (str_contains($description, self::MARKER_REJECT_ADDRESS)) {
            $refusal = new ValidationFailedException(
                ApiOperation::CreateOrder,
                true,
                $correlationId,
                ValidationFailedException::NOTHING_STORED_ERROR_CODE,
                26,
                ['recipient.postcode'],
                RefusalReason::PostcodeUnknown,
            );
            $refusal->attachApiText(sprintf('Kod pocztowy %s nie występuje w bazie kodów', $request->getRecipient()->getPostcode()));

            throw $refusal;
        }
        if (str_contains($description, self::MARKER_CARRIER_ERROR)) {
            $refusal = new UnknownApiErrorException(ApiOperation::CreateOrder, true, $correlationId, 'CARRIER_ERROR', 42);
            $refusal->attachApiText('Przewoźnik odrzucił przesyłkę: usługa niedostępna dla tej trasy (symulacja).');

            throw $refusal;
        }
        if (str_contains($description, self::MARKER_OUTCOME_UNKNOWN)) {
            throw new UnknownApiErrorException(ApiOperation::CreateOrder, true, $correlationId, 'ORDER_OUTCOME_UNKNOWN', 43);
        }

        foreach (self::PHASE_TWO_REFUSALS as $marker => [$code, $status, $reason, $text]) {
            if (str_contains($description, $marker)) {
                $refusal = new DefinitiveRefusalException(ApiOperation::CreateOrder, true, $correlationId, $code, $status, reason: $reason);
                $refusal->attachApiText($text);

                throw $refusal;
            }
        }

        if (str_contains($description, self::MARKER_BANK_UNVERIFIED)) {
            $account = $request->getCashOnDelivery()?->getBankAccount();

            throw new DefinitiveRefusalException(
                ApiOperation::CreateOrder,
                true,
                $correlationId,
                'BANK_ACCOUNT_NOT_VERIFIED',
                35,
                null === $account ? [] : [BankAccountMask::mask($account)],
            );
        }
        if (str_contains($description, self::MARKER_BANK_REQUIRED)) {
            throw new DefinitiveRefusalException(ApiOperation::CreateOrder, true, $correlationId, 'BANK_ACCOUNT_REQUIRED', 36);
        }

        if (str_contains($description, self::MARKER_REFUSE_POSTCODE)) {
            $postcode = $request->getRecipient()->getPostcode();
            $refusal = new BusinessRejectionException(
                ApiOperation::CreateOrder,
                true,
                $correlationId,
                reason: RefusalReason::PostcodeUnknown,
                provenNotStored: true,
                reasonParameters: ['postcode' => $postcode],
            );
            $refusal->attachApiText(sprintf('Kod pocztowy %s nie występuje w bazie kodów', $postcode));

            throw $refusal;
        }
        if (str_contains($description, self::MARKER_REFUSE_CARRIER)) {
            $refusal = new BusinessRejectionException(ApiOperation::CreateOrder, true, $correlationId);
            $refusal->attachApiText('Przewoźnik odrzucił przesyłkę: usługa niedostępna dla tej trasy (symulacja).');

            throw $refusal;
        }

        $hash = self::hashOf($identity);
        $net = MockValuation::netMinor($request);
        $gross = (int) round($net * 1.23);

        return new SubmittedOrder(
            self::orderNumberFor($identity),
            str_contains($description, self::MARKER_LABEL_DELAYED) ? [] : [self::waybillFor($identity)],
            null,
            $net,
            $gross,
            $gross,
            false,
            simulated: true,
        );
    }
}
