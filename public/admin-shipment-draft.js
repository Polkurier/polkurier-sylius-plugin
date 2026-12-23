/*
 * Keyboard focus after the parcel row buttons of the Polkurier shipment draft page (ADR-0014 W7d-D2, W7e).
 *
 * The live island of the parcel rows re-renders in place, so the `autofocus` attribute of the full page render does
 * nothing there. After a row action the component dispatches "polkurier:draft:parcel-rows" with the index of the added
 * row; this script focuses that row's first field, or the "Add parcel" button when the index is null (after a remove).
 * At the row limit there is no add button and nothing is focused. It builds no HTML and sends no request.
 */
(() => {
    'use strict';

    document.addEventListener('polkurier:draft:parcel-rows', (event) => {
        const island = event.target instanceof Element ? event.target : document;
        const focusRow = event.detail ? event.detail.focusRow : null;
        const target = Number.isInteger(focusRow)
            ? island.querySelector(`[data-polkurier-draft-parcel-row="${focusRow}"] input, [data-polkurier-draft-parcel-row="${focusRow}"] select`)
            : island.querySelector('[data-polkurier-draft-parcel-add]');
        if (target instanceof HTMLElement) {
            target.focus();
        }
    });
})();
