<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationFlow;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubject;
use Symfony\Component\HttpFoundation\Request;

/**
 * Keeps the payout account verification flow of one subject (a shipment or a local bank account) in the admin
 * session between the statement page, the code page and the confirmation (ADR-0021 W3, ADR-0010: post/redirect/get, no own JavaScript).
 *
 * One entry per subject, under `polkurier_sylius.bank_verification.<shipmentId>` for a shipment and under
 * `polkurier_sylius.bank_verification.account.<bankAccountId>` for a bank account (so the two never share a flow
 * whatever their ids), holding exactly
 * VerificationFlow::toArray(): scalars without the two-factor code, the PIN or the account number. Anything else under
 * the key (a foreign shape, a tampered value) reads as no flow. Used by the five verification actions and the GET
 * pages; the use cases never see the session.
 *
 * @internal
 */
final class VerificationFlowSession
{
    public const KEY_PREFIX = 'polkurier_sylius.bank_verification.';

    /**
     * The flow stored for the subject.
     *
     * @param Request $request    current admin request
     * @param VerificationSubject $subject shipment or bank account the flow belongs to
     *
     * @return VerificationFlow|null null without a session, without an entry or with an unreadable one
     */
    public function load(Request $request, VerificationSubject $subject): ?VerificationFlow
    {
        if (!$request->hasSession()) {
            return null;
        }

        return VerificationFlow::fromArray($request->getSession()->get(self::key($subject)));
    }

    /**
     * Stores the flow for the next step; only its scalar form is written.
     *
     * @param Request          $request    current admin request
     * @param VerificationSubject $subject shipment or bank account the flow belongs to
     * @param VerificationFlow $flow       state returned by the last step
     */
    public function save(Request $request, VerificationSubject $subject, VerificationFlow $flow): void
    {
        if ($request->hasSession()) {
            $request->getSession()->set(self::key($subject), $flow->toArray());
        }
    }

    /**
     * Drops the flow of the subject (it ended or must start again).
     *
     * @param Request $request    current admin request
     * @param VerificationSubject $subject shipment or bank account the flow belongs to
     */
    public function clear(Request $request, VerificationSubject $subject): void
    {
        if ($request->hasSession()) {
            $request->getSession()->remove(self::key($subject));
        }
    }

    /**
     * Saves the flow a step returned, or clears the entry when the step returned none.
     *
     * @param Request               $request    current admin request
     * @param VerificationSubject   $subject shipment or bank account the flow belongs to
     * @param VerificationFlow|null $flow       VerificationStepReport::$flow
     */
    public function store(Request $request, VerificationSubject $subject, ?VerificationFlow $flow): void
    {
        null === $flow ? $this->clear($request, $subject) : $this->save($request, $subject, $flow);
    }

    /**
     * Writes the flow a step returned only when the step changed it, and returns the flow to continue with.
     *
     * The step runs with the session released, so another tab may have stored a newer flow meanwhile. A step that
     * changed nothing (busy, too soon, invalid without a flow) must not put its stale copy back or clear the newer
     * one: the entry is left alone and re-read instead.
     *
     * @param Request               $request    current admin request
     * @param VerificationSubject   $subject shipment or bank account the flow belongs to
     * @param VerificationFlow|null $loaded     flow read before the step
     * @param VerificationFlow|null $returned   VerificationStepReport::$flow
     *
     * @return VerificationFlow|null the stored flow to navigate by
     */
    public function storeIfChanged(Request $request, VerificationSubject $subject, ?VerificationFlow $loaded, ?VerificationFlow $returned): ?VerificationFlow
    {
        if ($loaded?->toArray() === $returned?->toArray()) {
            return $this->load($request, $subject);
        }
        $this->store($request, $subject, $returned);

        return $returned;
    }

    /** Session key of the subject's flow. */
    public static function key(VerificationSubject $subject): string
    {
        return self::KEY_PREFIX . ($subject->isShipment() ? '' : 'account.') . $subject->id();
    }
}
