/* Unit tests for the course/category availability admin settings (design: Course/category
   availability). Runs describe() against the SAME tests/fixtures/availability_summary_cases.json
   fixture the PHP side (local_datacurso_heatmap\local\availability::summary_lines()/describe())
   uses, so a future edit to either side that breaks parity fails a test immediately (design:
   "Live summary parity"). Also exercises readState()/init() against a small stub DOM, and checks
   src/build parity, the same convention every other AMD module in this plugin uses. */
'use strict';
// Cases: MDL-UNIT-009.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/availability_setting.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/availability_setting.min.js'), 'utf8');
const fixture = JSON.parse(fs.readFileSync(
    path.join(plugin, 'tests/fixtures/availability_summary_cases.json'), 'utf8'
));

/**
 * Load either the authored source or the built distribution, returning its exported functions.
 *
 * @param {string} code Source text (source or built AMD file).
 * @param {boolean} amd True when `code` is the built AMD (`define(...)`) distribution.
 * @param {Object} context Extra globals to expose to the executed code (e.g. `document`).
 * @return {{describe: Function, readState: Function, init: Function}}
 */
function load(code, amd, context) {
    if (amd) {
        let exportsobj;
        vm.runInNewContext(code, Object.assign({}, context, {
            // Grunt's real AMD build calls the factory with an `exports` object as its first
            // argument and mutates it, rather than returning it.
            define(name, dependencies, factory) {
                assert.equal(name, 'local_datacurso_heatmap/availability_setting');
                assert.equal(dependencies.length, 1);
                assert.equal(dependencies[0], 'exports');
                const exportsholder = {};
                exportsobj = factory(exportsholder) || exportsholder;
            },
        }), {filename: 'availability_setting.min.js'});
        return exportsobj;
    }
    const sandbox = Object.assign({}, context, {console});
    vm.createContext(sandbox);
    vm.runInContext(
        code
            .replace('export const describe', 'const describe')
            .replace('export const readState', 'const readState')
            .replace('export const init', 'const init')
            + '\nthis.module = {describe, readState, init};',
        sandbox
    );
    return sandbox.module;
}

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    for (const testcase of fixture.cases) {
        test(`${implementation}: describe() — ${testcase.name}`, () => {
            const {describe} = load(code, amd, {});
            // Array.from(): describe() runs inside a `vm` sandbox, so it returns an Array from
            // THAT realm. Node's assert.deepEqual flags two structurally-identical arrays from
            // different realms as "not reference-equal" rather than silently passing -- copying
            // into a plain host-realm array first is this codebase's own established workaround
            // (every other *_test.cjs in this plugin compares scalars pulled out of such objects,
            // never the vm-native array/object itself).
            const lines = Array.from(describe(testcase.state, fixture.strings));
            assert.deepEqual(lines, testcase.expected);
        });
    }

    test(`${implementation}: describe() falls back to empty strings for an unknown key`, () => {
        const {describe} = load(code, amd, {});
        const lines = Array.from(
            describe({course: {mode: 'hide', count: 3}, category: {mode: 'all', labels: []}}, {})
        );
        assert.deepEqual(lines, ['', '']);
    });
}

/** Minimal stub element supporting the subset of the DOM API availability_setting.js relies on. */
function makeRadio(mode, checked) {
    return {type: 'radio', value: mode, checked};
}

function makeOption(text) {
    return {text};
}

function makeCard(kind, {mode = 'all', options = [], modes = ['all', 'hide', 'only'], closedmode, pickers = 1} = {}) {
    const listeners = {};
    const radios = modes.map(m => makeRadio(m, m === mode));
    const optioncards = radios.map(radio => ({
        classList: {_selected: false, toggle(name, force) { this._selected = force; }},
        querySelector: sel => (sel.includes('radio') ? radio : null),
    }));
    const select = {selectedOptions: options.map(makeOption)};
    const pickerlist = Array.from({length: pickers}, () => ({hidden: mode === (closedmode || 'all')}));
    const picker = pickerlist[0];
    const card = {
        dataset: closedmode ? {kind, closedmode} : {kind},
        addEventListener(evt, fn) { listeners[evt] = [...(listeners[evt] || []), fn]; },
        fire(evt) { (listeners[evt] || []).forEach(fn => fn()); },
        querySelectorAll(sel) {
            if (sel.includes('optioncard')) {
                return optioncards;
            }
            if (sel.includes('radio')) {
                return radios;
            }
            if (sel.includes('picker')) {
                return pickerlist;
            }
            return [];
        },
        querySelector(sel) {
            if (sel === 'select') {
                return select;
            }
            if (sel.includes('picker')) {
                return picker;
            }
            return null;
        },
    };
    return {card, radios, optioncards, select, picker, pickerlist};
}

function documentFixture(cards) {
    const summaryChildren = [];
    const summary = {
        set innerHTML(_v) { summaryChildren.length = 0; },
        appendChild(li) { summaryChildren.push(li); },
        _children: summaryChildren,
    };
    const island = {textContent: JSON.stringify(fixture.strings)};
    const body = {dataset: {}};
    const doc = {
        body,
        querySelectorAll(sel) {
            if (sel.includes('dchm-availability-card')) {
                return cards.map(c => c.card);
            }
            return [];
        },
        querySelector(sel) {
            if (sel.includes('dchm-availability-strings')) {
                return island;
            }
            if (sel.includes('dchm-availability-summary')) {
                return summary;
            }
            return null;
        },
        createElement() {
            return {textContent: '', get outerHTML() { return this.textContent; }};
        },
    };
    return {document: doc, summary, body};
}

for (const [implementation, code, amd] of [['source', source, false], ['distribution', runtime, true]]) {
    test(`${implementation}: init() renders the initial summary from the current DOM state`, () => {
        const courseCard = makeCard('course', {mode: 'all'});
        const categoryCard = makeCard('category', {mode: 'all'});
        const {document: doc, summary} = documentFixture([courseCard, categoryCard]);
        const {init} = load(code, amd, {document: doc});

        init();

        assert.equal(summary._children.length, 1);
        assert.equal(summary._children[0].textContent, fixture.strings.all);
    });

    test(`${implementation}: changing a card's mode toggles is-selected and the picker, and re-renders`, () => {
        const courseCard = makeCard('course', {mode: 'all'});
        const categoryCard = makeCard('category', {mode: 'all'});
        const {document: doc, summary} = documentFixture([courseCard, categoryCard]);
        const {init} = load(code, amd, {document: doc});
        init();

        // Simulate the admin switching the course card to "hide" with 2 courses selected.
        courseCard.radios.forEach(radio => { radio.checked = (radio.value === 'hide'); });
        courseCard.select.selectedOptions = [makeOption('Course A'), makeOption('Course B')];
        courseCard.card.fire('change');

        assert.equal(courseCard.picker.hidden, false, 'the picker must show once mode is not "all"');
        assert.equal(
            courseCard.optioncards[1].classList._selected, true,
            'the "hide" option card must gain is-selected'
        );
        assert.equal(summary._children.length, 2);
        assert.equal(summary._children[0].textContent, 'Hidden in 2 selected course(s).');
        assert.equal(summary._children[1].textContent, fixture.strings.rest_on);
    });

    test(`${implementation}: the consent scope card shows both pickers only for "selected"`, () => {
        const courseCard = makeCard('course', {mode: 'all'});
        const scopeCard = makeCard('consentscope', {
            mode: 'site', modes: ['site', 'selected'], closedmode: 'site', pickers: 2,
        });
        const {document: doc, summary} = documentFixture([courseCard, scopeCard]);
        const {init} = load(code, amd, {document: doc});
        init();
        assert.deepEqual(scopeCard.pickerlist.map(p => p.hidden), [true, true]);

        scopeCard.radios.forEach(radio => { radio.checked = (radio.value === 'selected'); });
        scopeCard.card.fire('change');
        assert.deepEqual(scopeCard.pickerlist.map(p => p.hidden), [false, false]);
        assert.equal(scopeCard.optioncards[1].classList._selected, true);
        // The availability summary only describes the availability cards.
        assert.equal(summary._children[0].textContent, fixture.strings.all);

        scopeCard.radios.forEach(radio => { radio.checked = (radio.value === 'site'); });
        scopeCard.card.fire('change');
        assert.deepEqual(scopeCard.pickerlist.map(p => p.hidden), [true, true]);
    });

    test(`${implementation}: init() is idempotent (a second call does not double-bind)`, () => {
        const courseCard = makeCard('course', {mode: 'all'});
        const categoryCard = makeCard('category', {mode: 'all'});
        const {document: doc, summary} = documentFixture([courseCard, categoryCard]);
        const {init} = load(code, amd, {document: doc});

        init();
        init();
        courseCard.radios.forEach(radio => { radio.checked = (radio.value === 'only'); });
        courseCard.select.selectedOptions = [makeOption('Course A')];
        courseCard.card.fire('change');

        // If init() had bound its change listener twice, the summary would contain duplicated
        // lines (each render() call appends fresh <li> nodes without first proving it cleared).
        assert.equal(summary._children.length, 2);
    });
}

test('src/build parity: availability_setting.min.js has a valid, resolvable source map', () => {
    const build = path.join(plugin, 'amd/build/availability_setting.min.js');
    const map = JSON.parse(fs.readFileSync(build + '.map', 'utf8'));
    assert.equal(map.version, 3);
    assert.equal(map.file, 'availability_setting.min.js');
    assert.ok(map.sources.length > 0);
    for (const src of map.sources) {
        assert.equal(fs.existsSync(path.resolve(path.dirname(build), src)), true);
    }
    assert.match(fs.readFileSync(build, 'utf8'), /\/\/# sourceMappingURL=availability_setting\.min\.js\.map/);
});
