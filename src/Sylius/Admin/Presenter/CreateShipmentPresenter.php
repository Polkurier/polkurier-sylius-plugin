<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Api\Exception\ValidationFailedException;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\CreateOrderHint;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentOutcome;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentReport;
use Polkurier\SyliusPlugin\Application\Submission\UnknownOutcomeKind;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of the "create order" action on a shipment draft from its report (R6,
 * ADR-0013). Follows DraftQuotePresenter: the outcome decides the flash type, every message that is not
 * a success ends with the failure category and the correlation id that leads to the log entries, and a
 * clear note says when the mock transport only simulated the order.
 *
 * Only codes are used: the API's own texts never reach the admin (they can carry the recipient's data).
 * Two failures get a hint of their own (CreateOrderHint: the weekend delivery refusal, and the Raben goods-security field),
 * and a rejected phone field gets one when the request orders the recipient's SMS notification. The bank-account
 * refusals of API 1.18.0 get a message of their own that names the masked accounts and where to verify them.
 * A recognised code-less refusal (ADR-0029) gets a message per reason and side (sender, recipient or both).
 * An uncertain outcome of CARRIER_ERROR or ORDER_OUTCOME_UNKNOWN (ADR-0029, K4) gets a message of its own that says
 * what the check in Polkurier can and cannot prove, and no API text or generic category sentence.
 * An address-field list from a VALIDATION_ERROR without a recognised reason is marked as possibly incomplete.
 *
 * @internal
 */
final class CreateShipmentPresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_create.';

    /** Shown paths are cut here so a long rejection list does not flood the flash. */
    private const MAX_SHOWN_PATHS = 10;

    /** API error codes that have a dedicated hint: code => translation key suffix. */
    /** Bank-account refusals of API 1.18.0 (ADR-0021) with a message of their own: code => translation key suffix. */
    private const BANK_ACCOUNT_REFUSALS = [
        'BANK_ACCOUNT_NOT_VERIFIED' => 'rejected_bank_account_not_verified',
        'BANK_ACCOUNT_REQUIRED' => 'rejected_bank_account_required',
    ];

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for the outcome of one create attempt.
     *
     * @param CreateShipmentReport $report  what CreateShipment ended with
     * @param ShipmentRequest|null $request the request the admin confirmed; used only to explain a rejected phone
     */
    public function present(CreateShipmentReport $report, ?ShipmentRequest $request = null): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId];

        if (CreateShipmentOutcome::Created === $report->outcome) {
            return $this->created($report, $parameters);
        }

        $failure = $report->failure;
        $type = match ($report->outcome) {
            CreateShipmentOutcome::Unknown => 'warning',
            default => 'error',
        };
        $message = match ($report->outcome) {
            CreateShipmentOutcome::NotSent => $this->translator->trans(self::KEY . 'not_sent', $parameters, self::DOMAIN),
            CreateShipmentOutcome::Rejected => $this->rejected($failure, $parameters),
            CreateShipmentOutcome::Unknown => $this->unknown($failure, $parameters),
            default => $this->translator->trans(self::KEY . 'refused.' . ($report->refusal?->value ?? 'unknown'), $parameters, self::DOMAIN),
        };

        if (null !== $failure) {
            $message .= ' ' . $this->hints($failure, $request);
            // A recognised refusal (ADR-0029) already names its cause; the generic category sentence would only repeat it.
            // The same goes for the K4 uncertain codes, whose messages already say what is known.
            if (null === $failure->refusalReason && UnknownOutcomeKind::Reconcilable === UnknownOutcomeKind::ofFailure($failure)) {
                $message = rtrim($message) . ' ' . $this->translator->trans($failure->category->translationKey());
            }
        }
        if ($report->simulated) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
        }

        return new ActionResult($type, $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }

    /** @param array<string, string> $parameters */
    private function created(CreateShipmentReport $report, array $parameters): ActionResult
    {
        $order = $report->order;
        if (null === $order) {
            throw new \LogicException('A created report always carries the order.');
        }

        $message = $this->translator->trans(self::KEY . 'created', $parameters + [
            '%number%' => $order->orderNumber,
            '%waybills%' => (string) \count($order->waybills),
        ], self::DOMAIN);
        if ($report->unsaved) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'unsaved', $parameters + ['%number%' => $order->orderNumber], self::DOMAIN);
        }
        if ($report->simulated) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
        }

        // An order that exists but could not be recorded needs the admin's attention, so it is not shown as plain success.
        return new ActionResult($report->unsaved ? 'warning' : 'success', $message);
    }

    /**
     * The "may exist" warning; when the API sent a text it only points at the shipment page, where the text is shown
     * escaped: a flash is translated and kept in the session, so the API's own text never goes into it (ADR-0029).
     *
     * @param array<string, string> $parameters
     */
    private function unknown(?AttemptFailure $failure, array $parameters): string
    {
        $key = match (UnknownOutcomeKind::ofFailure($failure)) {
            UnknownOutcomeKind::CarrierUnverified => 'unknown_carrier',
            UnknownOutcomeKind::OutcomeUnknown => 'unknown_outcome',
            UnknownOutcomeKind::Reconcilable => 'unknown',
        };
        $message = $this->translator->trans(self::KEY . $key, $parameters, self::DOMAIN);
        if (null !== $failure?->refusalText) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'unknown_text_on_page', $parameters, self::DOMAIN);
        }

        return $message;
    }

    /**
     * Which address a recognised refusal is about, read from the resolved draft field paths: the sender, the recipient,
     * or "any" when both (or something else, e.g. the label address) carry the value or nothing could be resolved.
     *
     * @param list<string> $paths
     */
    private function side(array $paths): string
    {
        $sender = false;
        $recipient = false;
        $other = false;
        foreach ($paths as $path) {
            match (true) {
                str_starts_with($path, 'sender.') => $sender = true,
                str_starts_with($path, 'recipient.') => $recipient = true,
                default => $other = true,
            };
        }

        return match (true) {
            $sender && !$recipient && !$other => 'sender',
            $recipient && !$sender && !$other => 'recipient',
            default => 'any',
        };
    }

    /** @param array<string, string> $parameters */
    private function rejected(?AttemptFailure $failure, array $parameters): string
    {
        if (null !== $failure && null !== $failure->refusalReason) {
            return $this->translator->trans(
                self::KEY . 'rejected_reason.' . $failure->refusalReason->value . '.' . $this->side($failure->fieldPaths),
                $parameters,
                self::DOMAIN,
            );
        }

        $bankAccountKey = self::BANK_ACCOUNT_REFUSALS[$failure->apiErrorCode ?? ''] ?? null;
        if (null !== $failure && null !== $bankAccountKey) {
            // Only the "not verified" refusal names accounts; without them the generic wording stays accurate.
            return [] !== $failure->accountMasks && 'BANK_ACCOUNT_NOT_VERIFIED' === $failure->apiErrorCode
                ? $this->translator->trans(self::KEY . $bankAccountKey . '_accounts', $parameters + ['%accounts%' => implode(', ', $failure->accountMasks)], self::DOMAIN)
                : $this->translator->trans(self::KEY . $bankAccountKey, $parameters, self::DOMAIN);
        }

        $paths = array_slice($failure->fieldPaths ?? [], 0, self::MAX_SHOWN_PATHS);
        if ([] === $paths) {
            return $this->translator->trans(self::KEY . 'rejected', $parameters, self::DOMAIN);
        }

        $message = $this->translator->trans(self::KEY . 'rejected_fields', $parameters + ['%fields%' => implode(', ', $paths)], self::DOMAIN);
        // K4: validation_errors lists only the fields found so far, so with a refusal text and no recognised reason it may be partial.
        if (null !== $failure && ValidationFailedException::NOTHING_STORED_ERROR_CODE === $failure->apiErrorCode && null !== $failure->refusalText) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'rejected_fields_incomplete', $parameters, self::DOMAIN);
        }

        return $message;
    }

    private function hints(AttemptFailure $failure, ?ShipmentRequest $request): string
    {
        $hints = [];
        $hint = CreateOrderHint::ofFailure($failure);
        if (null !== $hint) {
            $hints[] = $this->translator->trans($hint->translationKey(), [], self::DOMAIN);
        }
        if (null !== $request && $this->phoneRejectedWithSms($failure, $request)) {
            $hints[] = $this->translator->trans(self::KEY . 'hint.sms_phone', [], self::DOMAIN);
        }

        return implode(' ', $hints);
    }

    private function phoneRejectedWithSms(AttemptFailure $failure, ShipmentRequest $request): bool
    {
        $sms = array_filter(
            $request->getAdditionalServices(),
            static fn (string $code): bool => AdditionalService::tryFrom($code)?->requiresRecipientMobile() ?? false,
        );
        if ([] === $sms) {
            return false;
        }
        foreach ($failure->fieldPaths as $path) {
            if (str_contains(strtolower($path), 'phone')) {
                return true;
            }
        }

        return false;
    }
}
