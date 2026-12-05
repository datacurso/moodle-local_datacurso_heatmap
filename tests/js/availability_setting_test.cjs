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
const {createLoader, coreStrStub, langPack} = require('./helpers/amd_module.cjs');

const plugin = path.resolve(__dirname, '..', '..');
const fixture = JSON.parse(fs.readFileSync(
    path.join(plugin, 'tests/fixtures/availability_summary_cases.json'), 'utf8'
));

/**
 * Load either the authored source or the built distribution, returning its exported functions.
 *
 * @param {boolean} amd True for the built AMD distribution, false for the ES source.
 * @param {Object} context Extra globals to expose to the executed code (e.g. `document`).
 * @param {Object} [str] The core/str double; English by default.
 * @return {{describe: Function, readState: Function, init: Function}}
 */
function load(amd, context, str = coreStrStub(langPack('en'))) {
    return createLoader(context, {'core/str': str}, amd)('local_datacurso_heatmap/availability_setting');
}

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    for (const testcase of fixture.cases) {
        test(`${implementation}: describe() — ${testcase.name}`, () => {
            const {describe} = load(amd, {});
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
        const {describe} = load(amd, {});
        const lines = Array.from(
            describe({course: {mode: 'hide', count: 3}, category: {mode: 'all', labels: []}}, {})
        );
        assert.deepEqual(lines, ['', '']);
    });
}

/** Minimal stub element supporting the subset of the DOM API availability_setting.js relies on. */
function makeOption(text) {
    return {text};
}

/**
 * A stub setting: the mode select (core template, inside data-region="dchm-availability-mode") and
 * one or more pickers whose selects hold the chosen courses or categories.
 */
function makeCard(kind, {mode = 'all', options = [], closedmode, pickers = 1} = {}) {
    const listeners = {};
    const modeselect = {value: mode};
    const select = {selectedOptions: options.map(makeOption)};
    const pickerlist = Array.from({length: pickers}, () => ({hidden: mode === (closedmode || 'all')}));
    const picker = pickerlist[0];
    const card = {
        dataset: closedmode ? {kind, closedmode} : {kind},
        addEventListener(evt, fn) { listeners[evt] = [...(listeners[evt] || []), fn]; },
        fire(evt) { (listeners[evt] || []).forEach(fn => fn()); },
        querySelectorAll(sel) {
            if (sel.includes('radio') || sel.includes('optioncard')) {
                throw new Error('the settings have no radio cards any more: ' + sel);
            }
            if (sel.includes('dchm-availability-picker')) {
                return pickerlist;
            }
            return [];
        },
        querySelector(sel) {
            if (sel === '[data-region="dchm-availability-mode"] select') {
                return modeselect;
            }
            if (sel === '[data-region="dchm-availability-picker"] select') {
                return select;
            }
            return null;
        },
    };
    return {card, modeselect, select, picker, pickerlist};
}

function documentFixture(cards) {
    const summaryChildren = [];
    const summary = {
        set innerHTML(_v) { summaryChildren.length = 0; },
        appendChild(li) { summaryChildren.push(li); },
        _children: summaryChildren,
    };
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

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    test(`${implementation}: init() renders the initial summary from the current DOM state`, async() => {
        const courseCard = makeCard('course', {mode: 'all'});
        const categoryCard = makeCard('category', {mode: 'all'});
        const {document: doc, summary} = documentFixture([courseCard, categoryCard]);
        const {init} = load(amd, {document: doc});

        await init();

        assert.equal(summary._children.length, 1);
        assert.equal(summary._children[0].textContent, fixture.strings.all);
    });

    test(`${implementation}: changing the mode select toggles the picker and re-renders`, async() => {
        const courseCard = makeCard('course', {mode: 'all'});
        const categoryCard = makeCard('category', {mode: 'all'});
        const {document: doc, summary} = documentFixture([courseCard, categoryCard]);
        const {init} = load(amd, {document: doc});
        await init();

        // Simulate the admin switching the course card to "hide" with 2 courses selected.
        courseCard.modeselect.value = 'hide';
        courseCard.select.selectedOptions = [makeOption('Course A'), makeOption('Course B')];
        courseCard.card.fire('change');

        assert.equal(courseCard.picker.hidden, false, 'the picker must show once mode is not "all"');
        assert.equal(summary._children.length, 2);
        assert.equal(summary._children[0].textContent, 'Hidden in 2 selected courses.');
        assert.equal(summary._children[1].textContent, fixture.strings.rest_on);
    });

    test(`${implementation}: the consent scope shows both pickers only for "selected"`, async() => {
        const courseCard = makeCard('course', {mode: 'all'});
        const scopeCard = makeCard('consentscope', {
            mode: 'site', closedmode: 'site', pickers: 2,
        });
        const {document: doc, summary} = documentFixture([courseCard, scopeCard]);
        const {init} = load(amd, {document: doc});
        await init();
        assert.deepEqual(scopeCard.pickerlist.map(p => p.hidden), [true, true]);

        scopeCard.modeselect.value = 'selected';
        scopeCard.card.fire('change');
        assert.deepEqual(scopeCard.pickerlist.map(p => p.hidden), [false, false]);
        // The availability summary only describes the availability cards.
        assert.equal(summary._children[0].textContent, fixture.strings.all);

        scopeCard.modeselect.value = 'site';
        scopeCard.card.fire('change');
        assert.deepEqual(scopeCard.pickerlist.map(p => p.hidden), [true, true]);
    });

    test(`${implementation}: init() is idempotent (a second call does not double-bind)`, async() => {
        const courseCard = makeCard('course', {mode: 'all'});
        const categoryCard = makeCard('category', {mode: 'all'});
        const {document: doc, summary} = documentFixture([courseCard, categoryCard]);
        const {init} = load(amd, {document: doc});

        await init();
        await init();
        courseCard.modeselect.value = 'only';
        courseCard.select.selectedOptions = [makeOption('Course A')];
        courseCard.card.fire('change');

        // If init() had bound its change listener twice, the summary would contain duplicated
        // lines (each render() call appends fresh <li> nodes without first proving it cleared).
        assert.equal(summary._children.length, 2);
    });

    test(`${implementation}: init() takes the summary texts from core/str in the page language`, async() => {
        const courseCard = makeCard('course', {mode: 'all'});
        const categoryCard = makeCard('category', {mode: 'all'});
        const {document: doc, summary} = documentFixture([courseCard, categoryCard]);
        const str = coreStrStub(langPack('es'));
        const {init} = load(amd, {document: doc}, str);
        await init();
        assert.equal(summary._children[0].textContent, 'El heatmap está disponible en todos los cursos.');

        courseCard.modeselect.value = 'only';
        courseCard.select.selectedOptions = [makeOption('Course A')];
        courseCard.card.fire('change');
        assert.deepEqual(summary._children.map(li => li.textContent), [
            'Disponible solo en 1 curso seleccionado.',
            'El resto de los cursos permanece oculto.',
        ]);
        const keys = ['all', 'course_hide', 'course_only', 'course_hide_one', 'course_only_one', 'course_hide_none',
            'course_only_none', 'category_hide', 'category_only', 'category_hide_one', 'category_only_one',
            'category_hide_none', 'category_only_none', 'override', 'rest_on', 'rest_off', 'andmore'].map(key => `setting:availability:summary:${key}`);
        assert.deepEqual(str.requests.map(request => request.key), keys);
    });
}

test('the summary template no longer carries a JSON island of strings for the JavaScript', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/setting_availability_summary.mustache'), 'utf8');
    assert.doesNotMatch(template, /dchm-availability-strings|stringsjson/);
    const setting = fs.readFileSync(path.join(plugin, 'classes/admin/setting_availability_summary.php'), 'utf8');
    assert.doesNotMatch(setting, /stringsjson/);
});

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
