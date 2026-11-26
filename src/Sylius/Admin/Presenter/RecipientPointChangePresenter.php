<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\Draft\RecipientPointChange;
use Polkurier\SyliusPlugin\Application\Draft\RecipientPointChangeOutcome;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Messages of the "change recipient point" admin action on a shipment draft (ADR-0011 P11, ADR-0014 W7c).
 *
 * Sylius admin presenter shared by the POST action (ChangeRecipientPointAction, flash after the redirect) and the
 * live recipient point card (ShipmentDraftRecipientPointComponent, message in the card), so both say the same thing.
 * Built from OverrideRecipientPoint's outcome: the point name only on success (a public carrier label), the error
 * category and correlation id on failure. The point id typed by the admin is never echoed.
 *
 * @internal
 */
final class RecipientPointChangePresenter
{
    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.shipment_draft.recipient_point.';

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for the outcome of one change attempt: success only when the point was saved.
     *
     * @param RecipientPointChange $change outcome of OverrideRecipientPoint::change()
     */
    public function present(RecipientPointChange $change): ActionResult
    {
        return match ($change->outcome) {
            RecipientPointChangeOutcome::Saved => new ActionResult('success', $this->trans(self::KEY . 'saved', ['%name%' => (string) $change->pointName])),
            RecipientPointChangeOutcome::Failed => new ActionResult('error', $this->trans(self::KEY . 'failed', [
                '%message%' => null === $change->errorCategory ? '' : $this->translator->trans($change->errorCategory->translationKey()),
                '%correlation_id%' => $change->correlationId,
            ])),
            default => new ActionResult('error', $this->trans(self::KEY . $change->outcome->value)),
        };
    }

    /**
     * Message of the restore button.
     *
     * @param bool $restored whether an admin point was removed (false: the draft already used the customer's point)
     */
    public function restored(bool $restored): ActionResult
    {
        return new ActionResult('success', $this->trans(self::KEY . ($restored ? 'restored' : 'nothing_to_restore')));
    }

    /** The submitted point id or form fields were malformed; nothing was saved or asked. */
    public function invalid(): ActionResult
    {
        return new ActionResult('error', $this->trans(self::KEY . 'invalid'));
    }

    /** The draft was saved by someone else since the page was shown; nothing was saved. */
    public function conflict(): ActionResult
    {
        return new ActionResult('error', $this->trans('polkurier_sylius.shipment_draft.edit.conflict'));
    }

    /** The shipment can no longer be edited (state of the order or shipment); nothing was saved. */
    public function notEditable(): ActionResult
    {
        return new ActionResult('error', $this->trans('polkurier_sylius.shipment_draft.edit.not_editable'));
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, self::DOMAIN);
    }
}
