/* Unit tests for the metric-select-to-dchm:metric wiring and the
 * per-tab auto-submitting filters forms. */
'use strict';
// Cases: MDL-UNIT-014, MDL-UNIT-023.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const plugin = path.resolve(__dirname, '..', '..');
const {createLoader, coreStrStub, flush, langPack} = require('./helpers/amd_module.cjs');

function fixture(islandtext) {
    const selectListeners = {};
    const dispatched = [];
    const select = {
        value: 'scroll',
        addEventListener(name, fn) { selectListeners[name] = [...(selectListeners[name] || []), fn]; },
    };
    const island = {textContent: islandtext !== undefined ? islandtext : JSON.stringify({})};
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
 * @param {Object} [str] The core/str double; Spanish by default.
 * @return {Object} The module's exports.
 */
const loadModule = (document, amd, str = coreStrStub(langPack('es'))) => {
    const load = createLoader({document, CustomEvent: CustomEventStub}, {'core/str': str}, amd);
    return load('local_datacurso_heatmap/filters');
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const run = () => {
        const fx = fixture();
        const exportsobj = loadModule(fx.document, amd);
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
        const exportsobj = loadModule(fx.document, amd);
        exportsobj.init();
        exportsobj.init();
        assert.equal(fx.selectListeners.change.length, 1);
    });

    test(`${implementation}: no-ops when the metric select is absent from the page`, () => {
        const fx = fixture();
        fx.root.querySelector = () => null;
        const exportsobj = loadModule(fx.document, amd);
        assert.doesNotThrow(() => exportsobj.init());
    });

    test(`${implementation}: changing the metric updates the legend unit text from core/str`, async() => {
        const fx = fixture();
        const str = coreStrStub(langPack('es'));
        loadModule(fx.document, amd, str).init();
        fx.select.value = 'tiempo';
        fx.selectListeners.change.forEach(fn => fn());
        await flush();
        assert.equal(fx.unitnode.textContent, 'tiempo promedio en la actividad por estudiante');
        assert.deepEqual(str.requests, [{key: 'unitlabel:tiempo', component: 'local_datacurso_heatmap'}]);
    });

    test(`${implementation}: the legend unit text follows the page language`, async() => {
        const fx = fixture();
        loadModule(fx.document, amd, coreStrStub(langPack('en'))).init();
        fx.select.value = 'alcance';
        fx.selectListeners.change.forEach(fn => fn());
        await flush();
        assert.equal(fx.unitnode.textContent, '% of students reached');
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

    test(`${implementation}: the metric switch never reads unit texts from the JSON island`, async() => {
        const fx = fixture(JSON.stringify({metricunits: {tiempo: 'island text'}}));
        const exportsobj = loadModule(fx.document, amd);
        assert.doesNotThrow(() => exportsobj.init());
        fx.select.value = 'tiempo';
        fx.selectListeners.change.forEach(fn => fn());
        await flush();
        assert.equal(fx.unitnode.textContent, 'tiempo promedio en la actividad por estudiante');
    });
}

/**
 * Every tab's own auto-submitting filters form (no more generic "Apply
 * filters" button, see templates/tabfilters.mustache) -- "Periodo" preset chips, "Estudiantes"
 * cohort segmented control, "Grupo" select, all scoped to THAT tab's own form.
 */
for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const loadTabForm = fx => loadModule(fx.document, amd);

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

test('"Compare with" and "Students" are standard Moodle radios with the same names and values', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/tabfilters.mustache'), 'utf8');
    for (const [region, name] of [['compare-preset', '{{prefix}}comparepreset'], ['cohort-option', '{{cohortname}}']]) {
        const pattern = new RegExp(
            '<div class="form-check form-check-inline">\\s*<input type="radio" id="\\{\\{inputid\\}\\}" class="form-check-input"\\s+'
            + `data-region="${region}" name="${name.replace(/[{}]/g, '\\$&')}" value="\\{\\{value\\}\\}"`
        );
        assert.match(template, pattern, region);
    }
    assert.match(template, /<label for="\{\{inputid\}\}" class="form-check-label">\{\{label\}\}<\/label>/);
    const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
    assert.doesNotMatch(template, /chip|segmented/, 'no home-made chips or segmented control');
    assert.doesNotMatch(css, /-chip|-segmented|filterchip/, 'their CSS is gone');
});
