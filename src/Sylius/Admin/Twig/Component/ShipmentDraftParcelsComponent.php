<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ParcelRowLayout;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ShipmentDraftType;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRequestGuard;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * Parcel rows of an editable shipment draft as a live island inside the main draft form (ADR-0014 W7e, ADR-0010).
 *
 * Sylius admin adapter: the "add" and "remove" row buttons re-render only the rows instead of posting the whole form to
 * UpdateShipmentDraftAction, so values typed into other fields of the page stay where they are. The buttons remain
 * submit buttons of the main form (`parcel_rows`), which is the fallback without JavaScript. The new layout comes from
 * ParcelRowLayout, shared with that action. The rows are rendered with a partial form of the same name as
 * ShipmentDraftType holding only its `parcels` collection (ShipmentDraftType::parcelsOptions()), so every field has the
 * name and id of the full form and is saved by the main form's intent buttons as before.
 *
 * The only browser state is the raw text of the six row fields (`rows`, bounded by bound()) and whether the list changed:
 * the actions check the administrator role but carry no CSRF token of their own, because they read no draft, store
 * nothing and call no API; saving stays a POST of the main form under its own token and form basis (G1). After an action
 * the browser event EVENT tells public/admin-shipment-draft.js which row to focus (W7d-D2). The first render may get the
 * page's FormView of the collection, so validation errors of a refused save (422) stay at their rows.
 *
 * @internal
 */
#[AsLiveComponent]
final class ShipmentDraftParcelsComponent
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    /** Browser event after a row action; payload `{focusRow: int|null}` (null: the add button). */
    public const EVENT = 'polkurier:draft:parcel-rows';

    /** Fields of one row, as named by ShipmentDraftParcelType. */
    public const ROW_FIELDS = ['lengthCm', 'widthCm', 'heightCm', 'weight', 'amount', 'packType'];

    /** Longest value kept from the browser for one row field; the valid values are far shorter. */
    public const FIELD_MAX_LENGTH = 32;

    /** Name of the main draft form (the block prefix of ShipmentDraftType), used for the partial form. */
    private const FORM_NAME = 'polkurier_sylius_shipment_draft';

    /**
     * Raw values of the row fields as typed, by row and field name.
     *
     * @var list<array<string, string>>
     */
    #[LiveProp(writable: true)]
    public array $rows = [];

    /** Whether the row layout changed since the draft was rendered; shows the "not saved yet" notice. */
    #[LiveProp]
    public bool $changed = false;

    /** Row whose first field gets `autofocus` (W7d-D2); with `changed` and null the add button gets it. */
    public ?int $focusRow = null;

    /** The page's view of the `parcels` collection, on the first render only. */
    private ?FormView $pageView = null;

    private ?FormView $view = null;

    private bool $limitReached = false;

    public function __construct(
        private readonly FormFactoryInterface $forms,
        private readonly AdminRequestGuard $guard,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * First render from the draft page: takes the row values from the page's view of the collection and renders that
     * view, so the page's validation errors stay visible.
     *
     * @param FormView|null $parcels view of the `parcels` child of the main draft form; null renders `rows`
     */
    public function mount(?FormView $parcels = null): void
    {
        if (null === $parcels) {
            return;
        }
        $this->pageView = $parcels;
        $rows = [];
        foreach ($parcels as $row) {
            $values = [];
            foreach (self::ROW_FIELDS as $field) {
                $value = isset($row[$field]) ? $row[$field]->vars['value'] ?? '' : '';
                $values[$field] = is_scalar($value) ? (string) $value : '';
            }
            $rows[] = $values;
        }
        $this->rows = $rows;
    }

    /**
     * Keeps the browser state within the shape of the form (W5-D3): at most WireLimits::PARCEL_MAX_ROWS + 1 rows, only
     * the six row fields, scalar values as text of at most FIELD_MAX_LENGTH characters. A row that is not an array
     * becomes an empty row, so the indexes of the other rows stay. Runs after the first render's props are set and after
     * every hydration of a live request.
     */
    #[PostMount]
    #[PostHydrate]
    public function bound(): void
    {
        $rows = [];
        foreach (ParcelRowLayout::bounded($this->rows) as $row) {
            $values = [];
            foreach (self::ROW_FIELDS as $field) {
                $value = is_array($row) ? $row[$field] ?? null : null;
                if (is_scalar($value)) {
                    $values[$field] = mb_substr((string) $value, 0, self::FIELD_MAX_LENGTH);
                }
            }
            $rows[] = $values;
        }
        $this->rows = $rows;
    }

    /**
     * The "Add parcel" button: like the `add` row button of UpdateShipmentDraftAction, without saving anything.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator
     */
    #[LiveAction]
    public function addRow(): void
    {
        $this->guard->assertAdministrator();
        $this->apply(ParcelRowLayout::add($this->rows));
    }

    /**
     * The "Remove" button of a row: like the `remove:<index>` row button of UpdateShipmentDraftAction; the only row and an
     * unknown index are left as they are.
     *
     * @param int $index zero-based index of the row to remove
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator
     */
    #[LiveAction]
    public function removeRow(#[LiveArg] int $index): void
    {
        $this->guard->assertAdministrator();
        $this->apply(ParcelRowLayout::remove($this->rows, $index));
    }

    /**
     * View of the `parcels` collection for the template: the page's view on the first render, otherwise a partial form of
     * the main form's name submitted with `rows` (no CSRF token, no validation, as the fallback row action), so names and
     * ids match the full form.
     */
    public function parcelsView(): FormView
    {
        if (null !== $this->pageView) {
            return $this->pageView;
        }
        if (null !== $this->view) {
            return $this->view;
        }

        $form = $this->forms->createNamedBuilder(self::FORM_NAME, FormType::class, null, [
            'csrf_protection' => false,
            'validation_groups' => false,
        ])
            ->add('parcels', CollectionType::class, ShipmentDraftType::parcelsOptions())
            ->getForm();
        $form->submit(['parcels' => $this->rows]);
        if ($this->limitReached) {
            $form->get('parcels')->addError(ParcelRowLayout::limitError($this->translator));
        }

        return $this->view = $form->createView()['parcels'];
    }

    /** Most rows the list may have; the add button is hidden at it. */
    public function rowLimit(): int
    {
        return WireLimits::PARCEL_MAX_ROWS;
    }

    private function apply(ParcelRowLayout $layout): void
    {
        /** @var list<array<string, string>> $rows the bounded rows of this component, in the same shape */
        $rows = $layout->rows;
        $this->rows = $rows;
        $this->changed = true;
        $this->limitReached = $layout->limitReached;
        $this->focusRow = $layout->focusRow;
        $this->pageView = null;
        $this->view = null;
        $this->dispatchBrowserEvent(self::EVENT, ['focusRow' => $layout->focusRow]);
    }
}
