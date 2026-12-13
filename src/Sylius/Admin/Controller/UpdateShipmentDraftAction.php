<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Application\Draft\DraftFormBasis;
use Polkurier\SyliusPlugin\Application\Draft\DraftSaveOutcome;
use Polkurier\SyliusPlugin\Application\Draft\DraftSection;
use Polkurier\SyliusPlugin\Application\Draft\InvalidDraftEditException;
use Polkurier\SyliusPlugin\Application\Draft\SaveShipmentDraft;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftQuoter;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftSourceFactory;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\Model\ShipmentDraftFormData;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ShipmentDraftType;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin action "save draft" (ADR-0011, decisions 5 and 8; slice P6): stores the admin's edits of a
 * shipment draft through the SaveShipmentDraft use case.
 *
 * POST only. Administrators only (ShipmentDraftAccess); the CSRF token is checked by the form itself
 * (token id polkurier_shipment_draft_<id>). Refused with a flash while the draft is not editable
 * (decision 11). An invalid form, or an edit the use case rejects, re-renders the page with status 422;
 * a version conflict flashes an error and redirects (post/redirect/get), as does success.
 *
 * The submit button carries the admin's intent (ADR-0014 W2a), all under the form's CSRF token: `save` (default)
 * only stores; `quote` stores, then prices the stored draft through ShipmentDraftQuoter, the same path as the
 * standalone quote action; `create` stores, then redirects to the confirmation page (GET, no API call), where
 * the order is created by its own POST and token. Nothing but the save runs when the save fails.
 * The quote intent releases the session lock after the "saved" flash and before the API call (ADR-0019 PERF-07).
 *
 * Before anything else the submitted form basis (ADR-0014 G1) is compared with the basis of the draft as it is now:
 * a missing or invalid token, or sections whose values changed since the page was rendered, refuse the whole
 * submission with a flash and a redirect, before validation and before any save, quote or create.
 *
 * A parcel row button (ADR-0014 W5-D1, field `parcel_rows`: `add` or `remove:<index>`) is a submission of the same form
 * that only changes the row layout: the page is rendered again (200) with the submitted values and a notice that the
 * list is not saved yet; nothing is saved and no API is called. An unknown button value, or an invalid CSRF token, is
 * refused with a flash and a redirect; the basis check applies as for a save.
 *
 * A "pick" button of the price comparison table (ADR-0014 W6c, field `pick_service`: a Polkurier service code) is the
 * same form submitted as a plain save with the service replaced by the picked one: the value is written into the
 * submitted `serviceCode` before the form handles the request, so the service choices stay the only whitelist, and the
 * basis check, validation and save run unchanged. A value that is not a service code, or that comes together with a
 * parcel row button, is refused with a flash and a redirect.
 *
 * @internal
 */
final class UpdateShipmentDraftAction
{
    /** Use-case field names that have no form field of the same name. */
    private const FIELD_ALIASES = ['sender' => 'senderId', 'parcels' => 'parcels', 'coverAddressId' => 'coverAddress'];

    /** Request field of the add / remove parcel row buttons (ADR-0014 W5-D1): `add` or `remove:<index>`. */
    public const PARCEL_ROWS_FIELD = 'parcel_rows';

    /** Accepted values of PARCEL_ROWS_FIELD; anything else is refused without touching the form. */
    private const PARCEL_ROWS_PATTERN = '/^(add|remove:(\d{1,2}))$/D';

    /** Request field of the "pick" buttons of the price comparison (ADR-0014 W6c): the Polkurier service code to save the draft with. */
    public const PICK_SERVICE_FIELD = 'pick_service';

    /** Request field of the submit buttons that says what to do after the save. */
    public const INTENT_FIELD = 'intent';

    public const INTENT_SAVE = 'save';

    public const INTENT_QUOTE = 'quote';

    public const INTENT_CREATE = 'create';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly FormFactoryInterface $forms,
        private readonly ShipmentDraftSourceFactory $sources,
        private readonly SaveShipmentDraft $save,
        private readonly ShipmentDraftProvider $drafts,
        private readonly ShipmentDraftPageRenderer $renderer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
        private readonly ShipmentDraftQuoter $quoter,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    public function __invoke(Request $request, int $id): Response
    {
        $shipment = $this->access->shipment($id);
        $channelCode = $this->access->channelCodeOf($shipment);

        if (!ShipmentDraftPageRenderer::isEditable($shipment)) {
            return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.not_editable');
        }
        if ($this->access->isSubmitted($id)) {
            return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.submitted');
        }

        // The draft is cached by the provider, so rendering the errors below reuses it.
        $draft = $this->drafts->forShipment($shipment);
        // Computed on the server (never taken from the form); an untouched section equal to it stores nothing.
        $inherited = $this->drafts->inheritedFor($shipment);
        // The same lists as the rendered page; the service choices are the only whitelist of the service (ADR-0014 W6-D5).
        $options = $this->renderer->formOptions($draft, $channelCode);

        $parameters = $request->request->all();
        if (array_key_exists(self::PARCEL_ROWS_FIELD, $parameters)) {
            $rowAction = $parameters[self::PARCEL_ROWS_FIELD];
            if (!is_string($rowAction) || 1 !== preg_match(self::PARCEL_ROWS_PATTERN, $rowAction, $match)) {
                return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.parcel_rows_invalid');
            }
            if (array_key_exists(self::PICK_SERVICE_FIELD, $parameters)) {
                return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.pick_service_invalid');
            }
            // A row action only re-renders the form: nothing is validated, so the half-typed new row shows no errors.
            $form = $this->forms->create(ShipmentDraftType::class, ShipmentDraftFormData::forSubmission($inherited), $options + ['validation_groups' => false]);

            return $this->changeParcelRows($request, $shipment, $id, $form, $parameters, isset($match[2]) ? (int) $match[2] : null);
        }

        $form = $this->forms->create(ShipmentDraftType::class, ShipmentDraftFormData::forSubmission($inherited), $options);
        if (array_key_exists(self::PICK_SERVICE_FIELD, $parameters)) {
            $picked = $parameters[self::PICK_SERVICE_FIELD];
            if (!is_string($picked) || 1 !== preg_match(Carrier::CODE_PATTERN, $picked)) {
                return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.pick_service_invalid');
            }
            // The picked service replaces the submitted one; the choice whitelist of the form still decides if it is valid.
            if (is_array($parameters[$form->getName()] ?? null)) {
                $parameters[$form->getName()]['serviceCode'] = $picked;
                $request->request->replace($parameters);
            }
        }
        $form->handleRequest($request);
        if (!$form->isSubmitted()) {
            return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.not_submitted');
        }

        /** @var ShipmentDraftFormData $data */
        $data = $form->getData();
        // The basis check runs first: it subsumes most version conflicts and names the changed sections, and it
        // must refuse before validation, so a drifted form with an error is not re-rendered with stale values. The
        // version lock in the store stays as the second line of defence (milliseconds inside this request).
        $refusal = $this->refuseDriftedBasis($request, $shipment, $id, $data->basis);
        if (null !== $refusal) {
            return $refusal;
        }

        if ($form->isValid()) {
            try {
                $outcome = ($this->save)($this->sources->fromShipment($shipment), $data->toDraftEdit(), $data->version, $inherited);
                $this->drafts->reset();
            } catch (DraftConflictException) {
                $this->drafts->reset();

                return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.conflict');
            } catch (InvalidDraftEditException $exception) {
                $field = self::FIELD_ALIASES[$exception->field] ?? $exception->field;
                $target = $form->has($field) ? $form->get($field) : $form;
                $target->addError(new FormError('polkurier_sylius.shipment_draft_form.invalid', 'polkurier_sylius.shipment_draft_form.invalid'));

                return $this->renderer->render($shipment, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->afterSave($request, $shipment, $id, $channelCode, $outcome);
        }

        return $this->renderer->render($shipment, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Adds or removes a parcel row of the submitted form and shows the page again (ADR-0014 W5-D1): the submitted values
     * are kept, the row layout changes, and nothing is saved, so the version and the stored draft stay as they are and no
     * API is called. A new row has empty dimensions and weight, amount 1 and the pack type of the last row (W5-D6); a row
     * is not added at the limit (an error at the parcel list instead), and the only row is not removed. A form whose CSRF
     * token is invalid, and a form rendered from values that changed since (G1), are refused like a save.
     *
     * @param array<string, mixed> $parameters the POST parameters, untrusted
     * @param int|null             $remove     index of the row to remove; null adds a row
     */
    private function changeParcelRows(Request $request, ShipmentInterface $shipment, int $id, FormInterface $form, array $parameters, ?int $remove): Response
    {
        $payload = $parameters[$form->getName()] ?? null;
        if (!is_array($payload)) {
            return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.parcel_rows_invalid');
        }

        // Bounded before anything else, as the form's own PRE_SUBMIT listener does, so a huge list costs nothing here.
        $rows = is_array($payload['parcels'] ?? null) ? array_values(array_slice($payload['parcels'], 0, WireLimits::PARCEL_MAX_ROWS + 1)) : [];
        $limitReached = false;
        $focusRow = null;
        if (null === $remove) {
            if (count($rows) >= WireLimits::PARCEL_MAX_ROWS) {
                $limitReached = true;
            } else {
                $rows[] = self::newParcelRow($rows);
                $focusRow = count($rows) - 1;
            }
        } elseif (count($rows) > 1 && array_key_exists($remove, $rows)) {
            unset($rows[$remove]);
            $rows = array_values($rows);
        }
        $payload['parcels'] = $rows;

        $form->submit($payload);
        foreach ($form->getErrors() as $error) {
            if ($error instanceof FormError && $error->getCause() instanceof CsrfToken) {
                return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.parcel_rows_invalid');
            }
        }

        /** @var ShipmentDraftFormData $data */
        $data = $form->getData();
        $refusal = $this->refuseDriftedBasis($request, $shipment, $id, $data->basis);
        if (null !== $refusal) {
            return $refusal;
        }

        if ($limitReached && $form->has('parcels')) {
            $max = ['%max%' => (string) WireLimits::PARCEL_MAX_ROWS];
            $form->get('parcels')->addError(new FormError(
                $this->translator->trans('polkurier_sylius.shipment_draft_form.parcels_too_many', $max, 'validators'),
                'polkurier_sylius.shipment_draft_form.parcels_too_many',
                $max,
            ));
        }

        return $this->renderer->render($shipment, $form, Response::HTTP_OK, parcelRowsChanged: true, focusParcelRow: $focusRow);
    }

    /**
     * The submitted values of a new parcel row (W5-D6): dimensions and weight empty, amount 1, the pack type of the last
     * row (the standard one when there is none or it is not a string; the form refuses an unknown value).
     *
     * @param list<mixed> $rows the submitted rows, untrusted
     *
     * @return array<string, string>
     */
    private static function newParcelRow(array $rows): array
    {
        $last = [] === $rows ? null : $rows[count($rows) - 1];
        $packType = is_array($last) && is_string($last['packType'] ?? null) ? $last['packType'] : PackType::Standard->value;

        return ['lengthCm' => '', 'widthCm' => '', 'heightCm' => '', 'weight' => '', 'amount' => '1', 'packType' => $packType];
    }

    /**
     * Refuses a submission whose form basis is missing, invalid, or differs from the basis of the current draft
     * (ADR-0014 G1, O2, O3): the untouched fields of such a form carry values that are no longer inherited and would
     * be stored as overrides. Nothing is saved; the provider forgets its draft so the next page shows fresh values.
     *
     * @param string|null $token basis token submitted with the form, untrusted
     *
     * @return RedirectResponse|null the refusal, or null when the form was rendered from the current values
     */
    private function refuseDriftedBasis(Request $request, ShipmentInterface $shipment, int $id, ?string $token): ?RedirectResponse
    {
        $seen = DraftFormBasis::fromToken($token);
        if (null === $seen) {
            $this->drafts->reset();

            return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.outdated');
        }

        $drift = $this->drafts->formBasisFor($shipment)->driftFrom($seen);
        if ([] === $drift) {
            return null;
        }
        $this->drafts->reset();
        $sections = implode(', ', array_map(
            fn (DraftSection $section): string => $this->translator->trans('polkurier_sylius.ui.shipment_draft.section.' . $section->value, [], 'messages'),
            $drift,
        ));

        return $this->redirect($request, $id, 'error', 'polkurier_sylius.shipment_draft.edit.basis_changed', ['%sections%' => $sections]);
    }

    /**
     * Carries out the intent of the submit button once the draft is saved. The "saved" flash is said whenever the
     * stored draft changed (saved or discarded, W2b-3 P4); an edit that changed nothing says so only for the plain
     * save, while "quote" and "create" go on silently.
     */
    private function afterSave(Request $request, ShipmentInterface $shipment, int $id, string $channelCode, DraftSaveOutcome $outcome): RedirectResponse
    {
        $intent = $request->request->get(self::INTENT_FIELD);
        if (self::INTENT_QUOTE === $intent) {
            if ($outcome->changed()) {
                $this->flash($request, 'success', 'polkurier_sylius.shipment_draft.edit.saved');
            }
            $this->sessionRelease->release();
            $this->quoter->quote($request, $shipment, $channelCode);

            return $this->redirect($request, $id);
        }
        if (self::INTENT_CREATE === $intent) {
            if ($outcome->changed()) {
                $this->flash($request, 'success', 'polkurier_sylius.shipment_draft.edit.saved');
            }

            return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_create_confirm', ['id' => $id]));
        }

        return $outcome->changed()
            ? $this->redirect($request, $id, 'success', 'polkurier_sylius.shipment_draft.edit.saved')
            : $this->redirect($request, $id, 'info', 'polkurier_sylius.shipment_draft.edit.unchanged');
    }

    /**
     * @param array<string, string> $parameters flash message parameters
     */
    private function redirect(Request $request, int $id, ?string $type = null, ?string $messageKey = null, array $parameters = []): RedirectResponse
    {
        if (null !== $type && null !== $messageKey) {
            $this->flash($request, $type, $messageKey, $parameters);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }

    /**
     * @param array<string, string> $parameters message parameters
     */
    private function flash(Request $request, string $type, string $messageKey, array $parameters = []): void
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $this->translator->trans($messageKey, $parameters, 'flashes'));
        }
    }
}
