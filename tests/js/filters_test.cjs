/* Unit tests for the metric-select-to-dchm:metric wiring and the
 * per-tab auto-submitting filters forms. */
'use strict';
// Cases: MDL-UNIT-014, MDL-UNIT-023.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/filters.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/filters.min.js'), 'utf8');

function fixture(islandtext) {
    const selectListeners = {};
    const dispatched = [];
    const select = {
        value: 'scroll',
        addEventListener(name, fn) { selectListeners[name] = [...(selectListeners[name] || []), fn]; },
    };
    const island = {textContent: islandtext !== undefined ? islandtext : JSON.stringify({
        metricunits: {scroll: 'profundidad de scroll (%)', tiempo: 'tiempo en la actividad'},
    })};
    const unitnode = {textContent: ''};
    const metrichidden = {value: ''};
    // Hidden metric fields and reset links of the other tabs' forms (calendar, compare, findings).
    const otherhiddens = [{value: 'alcance'}, {value: 'alcance'}, {value: 'alcance'}];
    const otherlinks = [
        {href: 'https://example.com/local/datacurso_heatmap/view.php?courseid=2&metric=alcance&calfrom=2026-09-01#dchm-tab=calendar'},
        {href: 'https://example.com/local/datacurso_heatmap/view.php?courseid=2&metric=alcance'},
    ];
    const root = {
        dataset: {},
        dispatchEvent(event) { dispatched.push(event); },
        querySelector(selector) {
            if (selector.includes('metric-select')) {
                return select;
            }
            if (selector.includes('dchm-data')) {
                return island;
            }
            if (selector.includes('legend-unit')) {
                return unitnode;
            }
            if (selector.includes('metric-hidden')) {
                return metrichidden;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (selector.includes('name="metric"')) {
                return [metrichidden, ...otherhiddens];
            }
            if (selector.includes('metric=')) {
                return otherlinks;
            }
            return [];
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; }};
    return {root, select, selectListeners, dispatched, document, unitnode, metrichidden, otherhiddens, otherlinks};
}

/**
 * Fixture for the per-tab filters form auto-submit wiring (period chips, cohort, group),
 * one form per tab.
 */
function tabFormFixture() {
    const requestSubmitCalls = [];
    const fromInput = {value: '', focus() { fromInput.focused = true; }, focused: false};
    const toInput = {value: ''};
    const customRange = {hidden: true};

    function makeControl(value, data) {
        const listeners = {};
        return {
            value,
            dataset: data || {},
            addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
            fire(name, event) { (listeners[name] || []).forEach(fn => fn(event || {preventDefault() { /* no-op */ }})); },
        };
    }

    // The "Periodo" card's own preset chips became plain LINKS (the two date
    // inputs are now always visible and ARE the period, so there is no more "custom" radio option
    // to reveal -- see amd/src/filters.js's own wirePresetLinks()).
    const periodLinks = [
        makeControl('7', {from: '2026-09-19', to: '2026-09-25'}),
    ];
    const cohortRadio = makeControl('high');
    const groupSelect = makeControl('3');

    // The compare tab's own second "Comparar con" chip group -- same
    // interaction as the period chips, but its own `data-region` names so it can coexist with the
    // period group in the SAME form (see amd/src/filters.js's `wirePresetGroup()`).
    const compareFromInput = {value: '', disabled: false};
    const compareToInput = {value: '', disabled: false, focus() { compareToInput.focused = true; }, focused: false};
    const compareCustomRange = {hidden: true};
    const comparePresetRadios = [
        makeControl('previous', {from: '2026-08-13', to: '2026-09-11'}),
        makeControl('custom', {}),
    ];

    const form = {
        requestSubmit() {
            requestSubmitCalls.push({comparedisabled: [compareFromInput.disabled, compareToInput.disabled]});
        },
        // The export guard's own `wireExportGuard()` (report-export change) attaches a 'submit'
        // listener to every tab's own form; this fixture's own tests exercise none of that path
        // (see tests/js/export_guard_test.cjs instead), so a no-op stub is enough to let `init()`
        // wire the rest of the form without throwing.
        addEventListener() { /* no-op: covered separately by export_guard_test.cjs */ },
        querySelector(selector) {
            if (selector.includes('compare-range-from')) {
                return compareFromInput;
            }
            if (selector.includes('compare-range-to')) {
                return compareToInput;
            }
            if (selector.includes('compare-custom-range')) {
                return compareCustomRange;
            }
            if (selector.includes('range-from')) {
                return fromInput;
            }
            if (selector.includes('range-to')) {
                return toInput;
            }
            if (selector.includes('custom-range')) {
                return customRange;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (selector.includes('compare-preset')) {
                return comparePresetRadios;
            }
            if (selector.includes('period-preset-link')) {
                return periodLinks;
            }
            if (selector.includes('cohort-option')) {
                return [cohortRadio, groupSelect];
            }
            return [];
        },
    };

    const root = {
        dataset: {},
        querySelector(selector) {
            if (selector.includes('metric-select') || selector.includes('dchm-data') ||
                selector.includes('legend-unit') || selector.includes('metric-hidden')) {
                return null;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (selector.includes('tab-filters-form')) {
                return [form];
            }
            return [];
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; }};
    return {
        root, document, form, requestSubmitCalls, fromInput, toInput, customRange, periodLinks, cohortRadio, groupSelect,
        compareFromInput, compareToInput, compareCustomRange, comparePresetRadios,
    };
}

const loadAmd = document => {
    let exports;
    vm.runInNewContext(runtime, {
        document,
        CustomEvent: class {
            constructor(type, init) { this.type = type; this.detail = init && init.detail; }
        },
        // Grunt's real AMD build calls the factory with an `exports` object as its first argument
        // and mutates it, rather than returning it.
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datacurso_heatmap/filters');
            assert.equal(dependencies.length, 1);
            assert.equal(dependencies[0], 'exports');
            const exportsobj = {};
            exports = factory(exportsobj) || exportsobj;
        },
    }, {filename: 'filters.min.js'});
    return exports;
};

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    const run = () => {
        const fx = fixture();
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(fx.document);
        } else {
            const context = {
                document: fx.document,
                CustomEvent: class {
                    constructor(type, init) { this.type = type; this.detail = init && init.detail; }
                },
                console,
            };
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        exportsobj.init();
        return fx;
    };

    test(`${implementation}: changing the metric select dispatches a dchm:metric event with the new value, no reload`, () => {
        const {select, selectListeners, dispatched} = run();
        select.value = 'tiempo';
        selectListeners.change.forEach(fn => fn());
        assert.equal(dispatched.length, 1);
        assert.equal(dispatched[0].type, 'dchm:metric');
        assert.equal(dispatched[0].detail.metric, 'tiempo');
    });

    test(`${implementation}: does not wire twice on the same root`, () => {
        const fx = fixture();
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(fx.document);
        } else {
            const context = {
                document: fx.document,
                CustomEvent: class {
                    constructor(type, init) { this.type = type; this.detail = init && init.detail; }
                },
                console,
            };
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        exportsobj.init();
        exportsobj.init();
        assert.equal(fx.selectListeners.change.length, 1);
    });

    test(`${implementation}: no-ops when the metric select is absent from the page`, () => {
        const fx = fixture();
        fx.root.querySelector = () => null;
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(fx.document);
        } else {
            const context = {document: fx.document, console};
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        assert.doesNotThrow(() => exportsobj.init());
    });

    test(`${implementation}: changing the metric updates the legend unit text from the JSON island `, () => {
        const {select, selectListeners, unitnode} = run();
        select.value = 'tiempo';
        selectListeners.change.forEach(fn => fn());
        assert.equal(unitnode.textContent, 'tiempo en la actividad');
    });

    test(`${implementation}: changing the metric also syncs the map form's own hidden metric input ` +
        '(keeps the metric on a later auto-submit of another map control)', () => {
        const {select, selectListeners, metrichidden} = run();
        select.value = 'tiempo';
        selectListeners.change.forEach(fn => fn());
        assert.equal(metrichidden.value, 'tiempo');
    });

    // Case: MDL-UNIT-014.
    test(`${implementation}: changing the metric without reloading keeps it when another tab applies a filter`, () => {
        const {select, selectListeners, otherhiddens, otherlinks} = run();
        select.value = 'tiempo';
        selectListeners.change.forEach(fn => fn());
        otherhiddens.forEach(input => assert.equal(input.value, 'tiempo'));
        assert.equal(otherlinks[0].href,
            'https://example.com/local/datacurso_heatmap/view.php?courseid=2&metric=tiempo&calfrom=2026-09-01#dchm-tab=calendar');
        assert.equal(otherlinks[1].href, 'https://example.com/local/datacurso_heatmap/view.php?courseid=2&metric=tiempo');
    });

    test(`${implementation}: a malformed JSON island doesn't throw and leaves the unit text untouched`, () => {
        const fx = fixture('not json');
        let exportsobj;
        if (amd) {
            exportsobj = loadAmd(fx.document);
        } else {
            const context = {
                document: fx.document,
                CustomEvent: class {
                    constructor(type, init) { this.type = type; this.detail = init && init.detail; }
                },
                console,
            };
            vm.createContext(context);
            vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
            exportsobj = context.module;
        }
        assert.doesNotThrow(() => exportsobj.init());
        fx.select.value = 'tiempo';
        fx.selectListeners.change.forEach(fn => fn());
        assert.equal(fx.unitnode.textContent, '');
    });
}

/**
 * Every tab's own auto-submitting filters form (no more generic "Apply
 * filters" button, see templates/tabfilters.mustache) -- "Periodo" preset chips, "Estudiantes"
 * cohort segmented control, "Grupo" select, all scoped to THAT tab's own form.
 */
for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    const loadTabForm = fx => {
        if (amd) {
            return loadAmd(fx.document);
        }
        const context = {document: fx.document, console};
        vm.createContext(context);
        vm.runInContext(code.replace('export const init', 'const init') + '\nthis.module = {init};', context);
        return context.module;
    };

    test(`${implementation}: clicking a period preset link fills from/to and submits that tab's own form, ` +
        'without navigating (the dates are always visible now, no more custom radio)', () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        let prevented = false;
        fx.periodLinks[0].fire('click', {preventDefault() { prevented = true; }});
        assert.equal(prevented, true, 'a JS-enabled click must never fall through to the link\'s own navigation.');
        assert.equal(fx.fromInput.value, '2026-09-19');
        assert.equal(fx.toInput.value, '2026-09-25');
        assert.equal(fx.requestSubmitCalls.length, 1);
    });

    test(`${implementation}: selecting the "Período anterior" compare-with preset fills the ` +
        "compare from/to inputs and submits that tab's own form", () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.comparePresetRadios[0].fire('change');
        assert.equal(fx.compareFromInput.value, '2026-08-13');
        assert.equal(fx.compareToInput.value, '2026-09-11');
        assert.equal(fx.requestSubmitCalls.length, 1);
        assert.equal(fx.compareCustomRange.hidden, true);
    });

    test(`${implementation}: "Previous period" never sends the compare-with dates: both inputs are ` +
        'disabled (not validated, not submitted) when it is chosen', () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.comparePresetRadios[1].fire('change');
        fx.comparePresetRadios[0].fire('change');
        assert.equal(fx.requestSubmitCalls.length, 1);
        assert.deepEqual(fx.requestSubmitCalls[0].comparedisabled, [true, true]);
    });

    test(`${implementation}: "Custom" enables the compare-with inputs again`, () => {
        const fx = tabFormFixture();
        fx.comparePresetRadios[0].checked = true;
        loadTabForm(fx).init();
        fx.comparePresetRadios[1].fire('change');
        assert.equal(fx.compareFromInput.disabled, false);
        assert.equal(fx.compareToInput.disabled, false);
    });

    test(`${implementation}: on load, the compare-with inputs are disabled only while "Previous ` +
        'period" is the checked choice', () => {
        const previous = tabFormFixture();
        previous.comparePresetRadios[0].checked = true;
        loadTabForm(previous).init();
        assert.equal(previous.compareFromInput.disabled, true);
        assert.equal(previous.compareToInput.disabled, true);

        const custom = tabFormFixture();
        custom.comparePresetRadios[1].checked = true;
        loadTabForm(custom).init();
        assert.equal(custom.compareFromInput.disabled, false);
        assert.equal(custom.compareToInput.disabled, false);
    });

    test(`${implementation}: selecting "Personalizado" in the compare-with group reveals its own ` +
        'custom range without submitting, independently of the period group', () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.comparePresetRadios[1].fire('change');
        assert.equal(fx.compareCustomRange.hidden, false);
        assert.equal(fx.requestSubmitCalls.length, 0);
        assert.equal(fx.compareToInput.focused, false, 'only the from input is ever focused.');
        assert.equal(fx.customRange.hidden, true, 'the PERIOD group\'s own custom range must be untouched.');
    });

    test(`${implementation}: changing the cohort segmented control submits that tab's own form`, () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.cohortRadio.fire('change');
        assert.equal(fx.requestSubmitCalls.length, 1);
    });

    test(`${implementation}: changing the group select submits that tab's own form`, () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.groupSelect.fire('change');
        assert.equal(fx.requestSubmitCalls.length, 1);
    });

    test(`${implementation}: no-ops when no tab filters forms are present (minimal root fixture)`, () => {
        // Mirrors the plain metric-select-only fixture() above, whose querySelectorAll returns
        // nothing -- the wiring must tolerate zero forms instead of throwing.
        const fx = fixture();
        assert.doesNotThrow(() => loadTabForm(fx).init());
    });
}
