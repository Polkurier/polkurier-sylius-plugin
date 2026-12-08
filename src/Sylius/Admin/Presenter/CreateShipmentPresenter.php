<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentOutcome;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentReport;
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
 * Two error codes get a hint of their own (23: week collection, 26: Raben external transport security),
 * and a rejected phone field gets one when the request orders the recipient's SMS notification.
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
    private const CODE_HINTS = ['23' => 'hint.code_23', '26' => 'hint.code_26'];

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
            CreateShipmentOutcome::Unknown => $this->translator->trans(self::KEY . 'unknown', $parameters, self::DOMAIN),
            default => $this->translator->trans(self::KEY . 'refused.' . ($report->refusal?->value ?? 'unknown'), $parameters, self::DOMAIN),
        };

        if (null !== $failure) {
            $message .= ' ' . $this->hints($failure, $request);
            $message = rtrim($message) . ' ' . $this->translator->trans($failure->category->translationKey());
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

    /** @param array<string, string> $parameters */
    private function rejected(?AttemptFailure $failure, array $parameters): string
    {
        $paths = array_slice($failure->fieldPaths ?? [], 0, self::MAX_SHOWN_PATHS);
        if ([] === $paths) {
            return $this->translator->trans(self::KEY . 'rejected', $parameters, self::DOMAIN);
        }

        return $this->translator->trans(self::KEY . 'rejected_fields', $parameters + ['%fields%' => implode(', ', $paths)], self::DOMAIN);
    }

    private function hints(AttemptFailure $failure, ?ShipmentRequest $request): string
    {
        $hints = [];
        if (null !== $failure->apiErrorCode && isset(self::CODE_HINTS[$failure->apiErrorCode])) {
            $hints[] = $this->translator->trans(self::KEY . self::CODE_HINTS[$failure->apiErrorCode], [], self::DOMAIN);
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
