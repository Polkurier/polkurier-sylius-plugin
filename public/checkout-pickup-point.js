/*
 * Polkurier pickup points in the Sylius shop checkout (ADR-0009, decision 6).
 *
 * The shop's shipping form is not re-rendered when the customer picks another method, so the point
 * block has a section per point method; this script shows the section of the checked method and hides
 * the others, also after the block re-renders itself. Without this script every section stays visible
 * under its method name.
 *
 * It also runs the Polkurier points map widget. The "choose on the map" button runs the block's openMap
 * live action; its response carries the map token in the browser event "polkurier:pickup-point:map".
 * The script loads the widget files named in that event once, opens the map dialog and, when the
 * customer confirms a point, passes its id to the block's hidden selectPoint button, so the server
 * confirms and stores the point. The script builds no HTML and sends no request of its own.
 *
 * The admin shipment draft page loads the same file for the recipient point card (ADR-0012): the card
 * sends the same event with the method code "draft" and has the same hidden select button and failure
 * message; it has no method sections, so the section toggling finds nothing to do there. The sender's
 * drop-off point card (ADR-0037) sends the method code "sender" and the point functions ['send'] in the
 * event; without them the map shows only points where a parcel can be collected.
 */
(() => {
    'use strict';

    const SECTIONS = '[data-polkurier-pickup-point-for]';
    const MAP_EVENT = 'polkurier:pickup-point:map';

    /** @type {Map<string, Promise<void>>} widget files by URL, loaded once per page */
    const assets = new Map();
    /** @type {WeakMap<Element, Map<string, object>>} map widgets of each point block */
    const widgets = new WeakMap();

    const sync = () => {
        document.querySelectorAll(SECTIONS).forEach((section) => {
            const input = document.getElementById(section.dataset.polkurierPickupPointFor);
            const hidden = !(input instanceof HTMLInputElement && input.checked);
            if (section.hidden !== hidden) {
                section.hidden = hidden;
            }
        });
    };

    const load = (url, create) => {
        if (!assets.has(url)) {
            assets.set(url, new Promise((resolve, reject) => {
                const element = create(url);
                element.addEventListener('load', () => resolve(), { once: true });
                element.addEventListener('error', () => {
                    // Forget the failure, so the next click tries again.
                    assets.delete(url);
                    element.remove();
                    reject(new Error('Polkurier points map file could not be loaded.'));
                }, { once: true });
                document.head.append(element);
            }));
        }

        return assets.get(url);
    };

    const stylesheet = (url) => Object.assign(document.createElement('link'), { rel: 'stylesheet', href: url });
    const script = (url) => Object.assign(document.createElement('script'), { src: url, async: true });

    const isText = (value) => typeof value === 'string' && value !== '';

    const DEFAULT_FUNCTIONS = ['collect'];
    const KNOWN_FUNCTIONS = ['collect', 'send'];

    const functionsOf = (detail) => (Array.isArray(detail.functions) && detail.functions.length > 0 && detail.functions.every((value) => KNOWN_FUNCTIONS.includes(value))
        ? detail.functions
        : DEFAULT_FUNCTIONS);

    const sectionElement = (block, attribute, methodCode) => block.querySelector(`[${attribute}="${CSS.escape(methodCode)}"]`);

    const showFailure = (block, methodCode) => {
        const message = sectionElement(block, 'data-polkurier-map-failed', methodCode);
        if (message instanceof HTMLElement) {
            message.hidden = false;
        }
    };

    const confirmPoint = (block, methodCode, point) => {
        const id = point && (typeof point.id === 'string' || typeof point.id === 'number') ? String(point.id) : '';
        const button = sectionElement(block, 'data-polkurier-map-select', methodCode);
        if (id === '' || !(button instanceof HTMLButtonElement)) {
            return;
        }

        // Stimulus reads the action parameters when the button is clicked.
        button.dataset.livePointIdParam = id;
        button.click();
    };

    const widgetFor = (block, detail) => {
        if (!widgets.has(block)) {
            widgets.set(block, new Map());
        }
        const known = widgets.get(block);
        const functions = functionsOf(detail);
        const key = [detail.methodCode, detail.provider, functions.join(','), detail.baseUrl, detail.token].join('\n');
        if (!known.has(key)) {
            const options = {
                token: detail.token,
                baseUrl: detail.baseUrl,
                functions: [...functions],
                providers: [detail.provider],
            };
            if (isText(detail.country)) {
                options.country = detail.country;
            }

            const widget = new window.POLKURIER.PointsMap(options);
            // The dialog stays open after a confirmation until it is closed.
            widget.onConfirm((point) => {
                widget.closeMapDialog();
                confirmPoint(block, detail.methodCode, point);
            });
            known.set(key, widget);
        }

        return known.get(key);
    };

    const openMap = async (event) => {
        const block = event.target;
        const detail = event.detail;
        if (!(block instanceof Element) || !detail || ![detail.methodCode, detail.token, detail.provider, detail.script, detail.stylesheet, detail.baseUrl].every(isText)) {
            return;
        }

        try {
            await Promise.all([load(detail.stylesheet, stylesheet), load(detail.script, script)]);
            if (typeof window.POLKURIER?.PointsMap !== 'function') {
                throw new Error('Polkurier points map widget is missing.');
            }
            widgetFor(block, detail).showMapDialog();
        } catch {
            showFailure(block, detail.methodCode);
        }
    };

    const start = () => {
        sync();
        document.addEventListener('change', (event) => {
            if (event.target instanceof HTMLInputElement && event.target.type === 'radio') {
                sync();
            }
        });
        document.addEventListener(MAP_EVENT, openMap);
        // A live re-render of the block restores the sections as the server rendered them.
        new MutationObserver(sync).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden'] });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
