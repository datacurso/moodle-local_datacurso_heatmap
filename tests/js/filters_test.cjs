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
 * Fixture for one tab's filters form (task 3220): Period, Group, Grade level and Compare with are
 * selects that wait for "Apply"; only the period and compare-with selects fill or reveal dates.
 */
function tabFormFixture() {
    const requestSubmitCalls = [];
    const fromInput = {
        value: '2026-08-27', min: '2026-03-30', max: '2026-09-25', disabled: false,
        focus() { fromInput.focused = true; }, focused: false,
    };
    const toInput = {value: '2026-09-25', disabled: false};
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

    const periodSelect = makeControl('30');
    periodSelect.options = [
        {value: '7', dataset: {from: '2026-09-19', to: '2026-09-25'}},
        {value: '30', dataset: {from: '2026-08-27', to: '2026-09-25'}},
        {value: 'all', dataset: {from: '2026-06-01', to: '2026-09-25'}},
        {value: 'custom', dataset: {}},
    ];
    const cohortSelect = makeControl('all');
    const groupSelect = makeControl('0');

    const compareFromInput = {value: '', disabled: false, focus() { compareFromInput.focused = true; }, focused: false};
    const compareToInput = {value: '', disabled: false, focus() { compareToInput.focused = true; }, focused: false};
    const compareCustomRange = {hidden: true};
    const compareSelect = makeControl('previous');
    compareSelect.options = [
        {value: 'previous', dataset: {from: '2026-08-13', to: '2026-09-11'}},
        {value: 'custom', dataset: {}},
    ];

    const form = {
        requestSubmit() { requestSubmitCalls.push(true); },
        // The export guard is covered by tests/js/export_guard_test.cjs.
        addEventListener() { /* no-op */ },
        querySelector(selector) {
            const regions = [
                ['compare-range-from', compareFromInput], ['compare-range-to', compareToInput],
                ['compare-custom-range', compareCustomRange], ['compare-preset-select', compareSelect],
                ['period-select', periodSelect], ['range-from', fromInput], ['range-to', toInput],
                ['custom-range', customRange], ['cohort-select', cohortSelect], ['group-select', groupSelect],
            ];
            const match = regions.find(([region]) => selector.includes(`"${region}"`));
            return match ? match[1] : null;
        },
        querySelectorAll(selector) {
            const found = this.querySelector(selector);
            return found ? [found] : [];
        },
    };

    const root = {
        dataset: {},
        querySelector() { return null; },
        querySelectorAll(selector) {
            if (selector.includes('tab-filters-form')) {
                return [form];
            }
            return [];
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; }};
    return {
        root, document, form, requestSubmitCalls, fromInput, toInput, customRange, periodSelect, cohortSelect, groupSelect,
        compareFromInput, compareToInput, compareCustomRange, compareSelect,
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
 * Every tab's filters form (task 3220): one rule, everything waits for "Apply" except the metric.
 */
for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const loadTabForm = fx => loadModule(fx.document, amd);

    test(`${implementation}: choosing a period shortcut fills from/to, hides the dates and does not submit`, () => {
        const fx = tabFormFixture();
        fx.customRange.hidden = false;
        loadTabForm(fx).init();
        fx.periodSelect.value = '7';
        fx.periodSelect.fire('change');
        assert.equal(fx.fromInput.value, '2026-09-19');
        assert.equal(fx.toInput.value, '2026-09-25');
        assert.equal(fx.customRange.hidden, true);
        assert.equal(fx.fromInput.disabled, false, 'the dates still travel: they are the period.');
        assert.equal(fx.toInput.disabled, false);
        assert.equal(fx.requestSubmitCalls.length, 0);
    });

    test(`${implementation}: a hidden shortcut date never blocks "Apply" with the custom range limits`, () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.periodSelect.value = 'all';
        fx.periodSelect.fire('change');
        assert.equal(fx.fromInput.min, '');
        assert.equal(fx.fromInput.max, '');
        fx.periodSelect.value = 'custom';
        fx.periodSelect.fire('change');
        assert.equal(fx.fromInput.min, '2026-03-30', 'Custom gets its limits back.');
        assert.equal(fx.fromInput.max, '2026-09-25');
    });

    test(`${implementation}: "Custom" shows the dates, focuses From and does not submit`, () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.periodSelect.value = 'custom';
        fx.periodSelect.fire('change');
        assert.equal(fx.customRange.hidden, false);
        assert.equal(fx.fromInput.focused, true);
        assert.equal(fx.fromInput.value, '2026-08-27', 'the applied dates are kept as a starting point.');
        assert.equal(fx.requestSubmitCalls.length, 0);
    });

    test(`${implementation}: "Previous period" fills and disables the compare-with dates, without submitting`, () => {
        const fx = tabFormFixture();
        fx.compareSelect.value = 'custom';
        loadTabForm(fx).init();
        fx.compareSelect.value = 'previous';
        fx.compareSelect.fire('change');
        assert.equal(fx.compareFromInput.value, '2026-08-13');
        assert.equal(fx.compareToInput.value, '2026-09-11');
        assert.deepEqual([fx.compareFromInput.disabled, fx.compareToInput.disabled], [true, true]);
        assert.equal(fx.compareCustomRange.hidden, true);
        assert.equal(fx.requestSubmitCalls.length, 0);
    });

    test(`${implementation}: compare-with "Custom" enables and shows its dates, without submitting`, () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.compareSelect.value = 'custom';
        fx.compareSelect.fire('change');
        assert.equal(fx.compareCustomRange.hidden, false);
        assert.deepEqual([fx.compareFromInput.disabled, fx.compareToInput.disabled], [false, false]);
        assert.equal(fx.compareFromInput.focused, true);
        assert.equal(fx.compareToInput.focused, false);
        assert.equal(fx.customRange.hidden, true, 'the period dates are untouched.');
        assert.equal(fx.requestSubmitCalls.length, 0);
    });

    test(`${implementation}: on load, the compare-with dates are disabled only while "Previous period" is chosen`, () => {
        const previous = tabFormFixture();
        loadTabForm(previous).init();
        assert.deepEqual([previous.compareFromInput.disabled, previous.compareToInput.disabled], [true, true]);

        const custom = tabFormFixture();
        custom.compareSelect.value = 'custom';
        loadTabForm(custom).init();
        assert.deepEqual([custom.compareFromInput.disabled, custom.compareToInput.disabled], [false, false]);
    });

    test(`${implementation}: changing the grade level or the group waits for "Apply"`, () => {
        const fx = tabFormFixture();
        loadTabForm(fx).init();
        fx.cohortSelect.value = 'risk';
        fx.cohortSelect.fire('change');
        fx.groupSelect.value = '3';
        fx.groupSelect.fire('change');
        assert.equal(fx.requestSubmitCalls.length, 0);
    });

    test(`${implementation}: no-ops when no tab filters forms are present (minimal root fixture)`, () => {
        const fx = fixture();
        assert.doesNotThrow(() => loadTabForm(fx).init());
    });
}

const tabfilters = fs.readFileSync(path.join(plugin, 'templates/tabfilters.mustache'), 'utf8');

test('Period, Grade level and Compare with are selects; the URL names and values do not change', () => {
    assert.match(tabfilters, /<select class="form-control" id="\{\{prefix\}\}-period" data-region="period-select">/,
        'the period select has no name: the dates travel');
    assert.match(tabfilters, /<option value="\{\{value\}\}" data-from="\{\{from\}\}" data-to="\{\{to\}\}"/);
    assert.match(tabfilters, /<option value="custom"[^>]*>\{\{#str\}\}period:custom, local_datacurso_heatmap\{\{\/str\}\}<\/option>/);
    assert.match(tabfilters, /name="\{\{prefix\}\}from"/);
    assert.match(tabfilters, /name="\{\{prefix\}\}to"/);
    assert.match(tabfilters, /<select class="form-control" id="\{\{prefix\}\}-cohort" name="\{\{cohortname\}\}" data-region="cohort-select">/);
    assert.match(tabfilters, /<select class="form-control" id="\{\{prefix\}\}-comparepreset" name="\{\{prefix\}\}comparepreset"\s+data-region="compare-preset-select">/);
    assert.doesNotMatch(tabfilters, /type="radio"/, 'no radios left');
    assert.doesNotMatch(tabfilters, /period-preset-link|period:between|period:applyrange|compare:submit|<noscript>/);
    const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
    assert.doesNotMatch(tabfilters, /chip|segmented/, 'no home-made chips or segmented control');
    assert.doesNotMatch(css, /-chip|-segmented|filterchip/, 'their CSS is gone');
});

test('the filters keep one order in every view: Period, Group, Grade level, the view\'s own, then the buttons', () => {
    const at = region => tabfilters.indexOf(`data-region="${region}"`);
    const order = ['period-filter-card', 'group-filter-card', 'cohort-filter-card', 'metric-filter-card',
        'compare-range-filter-card', 'filter-actions'];
    order.forEach(region => assert.notEqual(at(region), -1, region));
    for (let i = 1; i < order.length; i++) {
        assert.ok(at(order[i - 1]) < at(order[i]), `${order[i - 1]} before ${order[i]}`);
    }
});

test('"Apply" and "Reset" sit together in the last block of the row', () => {
    const start = tabfilters.indexOf('data-region="filter-actions"');
    const end = tabfilters.indexOf('</div>', start);
    const block = tabfilters.slice(start, end);
    assert.match(block, /<button type="submit" class="btn btn-primary"[^>]*>\{\{#str\}\}applyfilters, local_datacurso_heatmap\{\{\/str\}\}<\/button>/);
    assert.match(block, /<a href="\{\{reseturl\}\}" class="btn btn-secondary[^"]*" data-region="reset-filters"/);
    for (const lang of ['en', 'es']) {
        const strings = fs.readFileSync(path.join(plugin, `lang/${lang}/local_datacurso_heatmap.php`), 'utf8');
        assert.match(strings, lang === 'en' ? /\$string\['applyfilters'\] = 'Apply';/ : /\$string\['applyfilters'\] = 'Aplicar';/);
        assert.doesNotMatch(strings, /'period:between'|'period:applyrange'|'compare:submit'/);
    }
});

test('the dates show only for "Custom", and always without JavaScript', () => {
    assert.match(tabfilters, /data-region="custom-range" \{\{\^iscustomperiod\}\}hidden\{\{\/iscustomperiod\}\}/);
    assert.match(tabfilters, /data-region="compare-custom-range" \{\{\^iscomparecustomactive\}\}hidden\{\{\/iscomparecustomactive\}\}/);
    const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
    assert.match(css, /body:not\(\.jsenabled\) \.local-datacurso-heatmap-customrange\s*\{\s*display:\s*flex !important/);
    assert.match(css, /body:not\(\.jsenabled\) \.local-datacurso-heatmap-periodselect\s*\{\s*display:\s*none/);
});
