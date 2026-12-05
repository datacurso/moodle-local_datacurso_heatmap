/* Unit tests for the "Descargar" card's own submit guard (report-export change, spec "Dirty-date
   JS guard, graceful no-JS"): amd/src/filters.js's `wireExportGuard()`, wired from `initFormFilters`
   inside `init()`. Covers the three submit outcomes for an export button click:
   - a genuine click with clean (applied) dates navigates through (never prevented);
   - a genuine click with an unapplied date edit is blocked and shows the card's own warning;
   - an *implicit* Enter keypress still focused in one of this form's own <input> fields is
     redirected to a plain filter-apply submit instead of exporting (see filters.js's own
     `wireExportGuard` docblock for why this case exists at all).

   Moved-to-infobar change: the export buttons (and their own warning line) are no longer DOM
   descendants of this form -- they render in the right-hand infobar, associated only via their own
   `form="<this form's own id>"` attribute (templates/exportcard.mustache). `exportButtons(form)`
   finds them through `form.elements` (the spec-correct way for a form-associated element that is
   not a DOM descendant), so these fixtures model the form's own `elements` collection instead of a
   DOM-containment `querySelector`. Mirrors filters_test.cjs's own fixture conventions (plain
   objects, no real DOM). */
'use strict';
// Cases: MDL-UNIT-035.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader, coreStrStub, langPack} = require('./helpers/amd_module.cjs');


/**
 * A minimal `<input>` stand-in: `value`/`defaultValue` for the dirty-date check, `tagName` so the
 * "focus is inside an INPUT" check can recognise it.
 *
 * @param {string} value Current value.
 * @param {string} defaultValue Value the input was rendered with (server-applied state).
 * @return {Object} Fake input element.
 */
function makeDateInput(value, defaultValue) {
    return {tagName: 'INPUT', type: 'date', value, defaultValue};
}

/**
 * A minimal named `<select>` stand-in (Group, Grade level, Compare with): its options remember
 * which one the page was rendered with (`defaultSelected`).
 *
 * @param {number} selectedIndex Option chosen now.
 * @param {number} renderedIndex Option the page was rendered with (server-applied state).
 * @return {Object} Fake select element.
 */
function makeSelect(selectedIndex, renderedIndex) {
    const options = [0, 1, 2].map(index => ({defaultSelected: index === renderedIndex}));
    return {tagName: 'SELECT', name: 'mapgroupid', selectedIndex, options};
}

/**
 * A minimal export `<button>` stand-in, usable as `event.submitter`. Moved-to-infobar change: it
 * also stands in for one of `form.elements`' own members, so it carries `closest()`, scoped to
 * whichever `card` fixture (its own "Descargar" card, holding the warning line) it belongs to.
 *
 * @param {string} format 'xlsx'|'pdf' (only used for readability; not asserted on directly).
 * @param {?Object} card The button's own export-card fixture ({@see cardFixture}), or null.
 * @return {Object} Fake button element.
 */
function makeExportButton(format, card = null) {
    return {
        tagName: 'BUTTON',
        dataset: {region: 'export-button', format},
        closest(selector) {
            return card && selector.includes('export-card') ? card : null;
        },
    };
}

/**
 * A minimal `[data-region="export-card"]` stand-in: only `querySelector` for its own warning line,
 * exactly what `wireExportGuard` reaches for once it finds a button belonging to this card.
 *
 * @param {Object} warning The card's own warning-line fixture.
 * @return {Object} Fake card element.
 */
function cardFixture(warning) {
    return {
        querySelector(selector) {
            return selector.includes('export-unapplied-warning') ? warning : null;
        },
    };
}

/**
 * Builds one tab's own `[data-region="tab-filters-form"]` fixture, wired only with what
 * `wireExportGuard` (and the rest of `initFormFilters`, which still runs against this same form)
 * needs: a `submit` listener registry, the `elements` collection standing in for the export
 * buttons (moved-to-infobar change: they are no longer DOM descendants, only form-associated via
 * their own `form="<id>"` attribute), and the date inputs under test.
 *
 * @param {Object} [options] `{dateInputs, containsActive, id}`.
 * @return {Object} `{form, fire, requestSubmitCalls, submitCalls, warning}`.
 */
function formFixture({dateInputs = [], selects = [], containsActive = () => false, id = 'dchm-map-filters-form'} = {}) {
    const listeners = {};
    const requestSubmitCalls = [];
    const submitCalls = [];
    const warning = {hidden: true};
    const card = cardFixture(warning);

    const form = {
        id,
        elements: [makeExportButton('xlsx', card), makeExportButton('pdf', card)],
        requestSubmit() { requestSubmitCalls.push(true); },
        submit() { submitCalls.push(true); },
        contains(element) { return containsActive(element); },
        addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
        querySelectorAll(selector) {
            if (selector.includes('input[type="date"]')) {
                return dateInputs;
            }
            if (selector.includes('select[name]')) {
                return selects;
            }
            return [];
        },
    };

    const fire = event => (listeners.submit || []).forEach(fn => fn(event));
    return {form, fire, requestSubmitCalls, submitCalls, warning};
}

/**
 * Builds the report-root + document fixture `init()` needs, with exactly ONE tab-filters-form.
 *
 * @param {Object} form The form fixture built by {@see formFixture}.
 * @param {?Object} activeElement `document.activeElement` for this scenario, or null.
 * @return {Object} `document` fake, ready to pass into the loaded module's `init()`.
 */
function documentFixture(form, activeElement) {
    const root = {
        dataset: {},
        querySelector: () => null,
        querySelectorAll(selector) {
            if (selector.includes('tab-filters-form')) {
                return [form];
            }
            return [];
        },
    };
    return {
        activeElement: activeElement || null,
        querySelector(selector) {
            assert.equal(selector, '[data-region="datacurso-heatmap-report"]');
            return root;
        },
    };
}

/** Minimal CustomEvent stand-in: the vm sandbox does not inherit Node's own global one. */
class CustomEventStub {
    constructor(type, init) {
        this.type = type;
        this.detail = init && init.detail;
    }
}

/**
 * Load the filters module from its source or its build, with a core/str double.
 *
 * @param {Object} document Fake document.
 * @param {boolean} amd True for the Grunt build, false for the ES source.
 * @return {Object} The module's exports.
 */
const loadModule = (document, amd) => {
    const stubs = {'core/str': coreStrStub(langPack('en'))};
    return createLoader({document, CustomEvent: CustomEventStub}, stubs, amd)('local_datacurso_heatmap/filters');
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const load = document => loadModule(document, amd);

    test(`${implementation}: a clean click on an export button is never prevented`, () => {
        const {form, fire} = formFixture({dateInputs: [makeDateInput('2026-09-01', '2026-09-01')]});
        const document = documentFixture(form, makeExportButton('xlsx'));
        load(document).init();

        let prevented = false;
        fire({submitter: makeExportButton('xlsx'), preventDefault() { prevented = true; }});
        assert.equal(prevented, false);
    });

    test(`${implementation}: an export click with an unapplied date edit is blocked and shows the warning`, () => {
        const {form, fire, warning} = formFixture({dateInputs: [makeDateInput('2026-09-15', '2026-09-01')]});
        const document = documentFixture(form, makeExportButton('pdf'));
        load(document).init();

        let prevented = false;
        fire({submitter: makeExportButton('pdf'), preventDefault() { prevented = true; }});
        assert.equal(prevented, true);
        assert.equal(warning.hidden, false);
    });

    test(`${implementation}: an implicit Enter still focused in this form's own date input applies instead of exporting`, () => {
        const active = makeDateInput('2026-09-20', '2026-09-01');
        const {form, fire, requestSubmitCalls, warning} = formFixture({
            dateInputs: [active],
            containsActive: element => element === active,
        });
        const document = documentFixture(form, active);
        load(document).init();

        let prevented = false;
        fire({submitter: makeExportButton('xlsx'), preventDefault() { prevented = true; }});
        assert.equal(prevented, true, 'the implicit submit must never fall through to export.php.');
        assert.equal(requestSubmitCalls.length, 1, 'it must re-submit the form to apply the filters.');
        assert.equal(warning.hidden, true, 'this is the apply path, not the unapplied-date warning.');
    });

    test(`${implementation}: a submit NOT from an export button is left alone even with dirty dates`, () => {
        const {form, fire, warning} = formFixture({dateInputs: [makeDateInput('2026-09-15', '2026-09-01')]});
        const document = documentFixture(form, null);
        load(document).init();

        let prevented = false;
        fire({submitter: {tagName: 'BUTTON', dataset: {}}, preventDefault() { prevented = true; }});
        assert.equal(prevented, false);
        assert.equal(warning.hidden, true);
    });

    test(`${implementation}: focus inside an input OUTSIDE this form does not trigger the implicit-Enter path`, () => {
        const outsideinput = makeDateInput('2026-09-20', '2026-09-01');
        const {form, fire, requestSubmitCalls} = formFixture({
            dateInputs: [makeDateInput('2026-09-01', '2026-09-01')],
            containsActive: () => false,
        });
        const document = documentFixture(form, outsideinput);
        load(document).init();

        fire({submitter: makeExportButton('xlsx'), preventDefault() { /* no-op */ }});
        assert.equal(requestSubmitCalls.length, 0);
    });

    test(`${implementation}: falls back to a document [form="id"] query when form.elements is unavailable`, () => {
        // A minimal test double with no `elements` collection at all -- exportButtons() must fall
        // back to querying the document for `[form="<id>"][data-region="export-button"]`, the same
        // relationship the real DOM's `elements` collection is built from.
        const warning = {hidden: true};
        const card = cardFixture(warning);
        const fallbackButton = makeExportButton('xlsx', card);
        const listeners = {};
        const form = {
            id: 'dchm-fallback-filters-form',
            requestSubmit() { /* not exercised here */ },
            contains: () => false,
            addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
            querySelectorAll(selector) {
                return selector.includes('input[type="date"]') ? [makeDateInput('2026-09-15', '2026-09-01')] : [];
            },
        };
        const fire = event => (listeners.submit || []).forEach(fn => fn(event));

        const root = {
            dataset: {},
            querySelector: () => null,
            querySelectorAll: selector => (selector.includes('tab-filters-form') ? [form] : []),
        };
        const document = {
            activeElement: null,
            querySelector(selector) {
                if (selector === '[data-region="datacurso-heatmap-report"]') {
                    return root;
                }
                if (selector === `[form="${form.id}"][data-region="export-button"]`) {
                    return null;
                }
                return null;
            },
            querySelectorAll(selector) {
                return selector === `[form="${form.id}"][data-region="export-button"]` ? [fallbackButton] : [];
            },
        };
        load(document).init();

        let prevented = false;
        fire({submitter: fallbackButton, preventDefault() { prevented = true; }});
        assert.equal(prevented, true);
        assert.equal(warning.hidden, false);
    });
    test(`${implementation}: an export click with a group or level changed and not applied is blocked (task 3220)`, () => {
        const {form, fire, warning} = formFixture({
            dateInputs: [makeDateInput('2026-09-01', '2026-09-01')],
            selects: [makeSelect(0, 0), makeSelect(2, 1)],
        });
        load(documentFixture(form, null)).init();

        let prevented = false;
        fire({submitter: makeExportButton('xlsx'), preventDefault() { prevented = true; }});
        assert.equal(prevented, true);
        assert.equal(warning.hidden, false);
    });

    test(`${implementation}: selects still on their applied option let the download through`, () => {
        const {form, fire, warning} = formFixture({
            dateInputs: [makeDateInput('2026-09-01', '2026-09-01')],
            selects: [makeSelect(1, 1), makeSelect(0, -1)],
        });
        load(documentFixture(form, null)).init();

        let prevented = false;
        fire({submitter: makeExportButton('pdf'), preventDefault() { prevented = true; }});
        assert.equal(prevented, false, 'a select rendered without a selected option starts on its first one.');
        assert.equal(warning.hidden, true);
    });
}
