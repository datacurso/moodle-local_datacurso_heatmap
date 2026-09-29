/* Unit tests for the "Descargar" card's own submit guard (report-export change, spec "Dirty-date
   JS guard, graceful no-JS"): amd/src/filters.js's `wireExportGuard()`, wired from `initFormFilters`
   inside `init()`. Covers the three submit outcomes for an export button click:
   - a genuine click with clean (applied) dates navigates through (never prevented);
   - a genuine click with an unapplied date edit is blocked and shows the card's own warning;
   - an *implicit* Enter keypress still focused in one of this form's own <input> fields is
     redirected to a plain filter-apply submit instead of exporting (see filters.js's own
     `wireExportGuard` docblock for why this case exists at all).
   Mirrors filters_test.cjs's own fixture conventions (plain objects, no real DOM). */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/filters.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/filters.min.js'), 'utf8');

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
 * A minimal export `<button>` stand-in, usable as `event.submitter`.
 *
 * @param {string} format 'xlsx'|'pdf' (only used for readability; not asserted on directly).
 * @return {Object} Fake button element.
 */
function makeExportButton(format) {
    return {tagName: 'BUTTON', dataset: {region: 'export-button', format}};
}

/**
 * Builds one tab's own `[data-region="tab-filters-form"]` fixture, wired only with what
 * `wireExportGuard` (and the rest of `initFormFilters`, which still runs against this same form)
 * needs: a `submit` listener registry, the warning line, and the date inputs under test.
 *
 * @param {Object} [options] `{dateInputs, containsActive}`.
 * @return {Object} `{form, fire, requestSubmitCalls, submitCalls, warning}`.
 */
function formFixture({dateInputs = [], containsActive = () => false} = {}) {
    const listeners = {};
    const requestSubmitCalls = [];
    const submitCalls = [];
    const warning = {hidden: true};

    const form = {
        requestSubmit() { requestSubmitCalls.push(true); },
        submit() { submitCalls.push(true); },
        contains(element) { return containsActive(element); },
        addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
        querySelector(selector) {
            if (selector.includes('export-unapplied-warning')) {
                return warning;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (selector.includes('input[type="date"]')) {
                return dateInputs;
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

const loadAmd = document => {
    let exports;
    vm.runInNewContext(runtime, {
        document,
        CustomEvent: class {
            constructor(type, init) { this.type = type; this.detail = init && init.detail; }
        },
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datacurso_heatmap/filters');
            assert.equal(dependencies.length, 0);
            exports = factory();
        },
    }, {filename: 'filters.min.js'});
    return exports;
};

const loadSource = document => {
    const context = {
        document,
        CustomEvent: class {
            constructor(type, init) { this.type = type; this.detail = init && init.detail; }
        },
        console,
    };
    vm.createContext(context);
    vm.runInContext(source.replace('export const init', 'const init') + '\nthis.module = {init};', context);
    return context.module;
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const load = document => (amd ? loadAmd(document) : loadSource(document));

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
}
