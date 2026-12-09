/* Unit tests for the before/after compare table's interactivity:
   click-to-sort by "Cambio de alcance" and row click-through to the activity detail drawer. */
'use strict';
// Cases: MDL-UNIT-029.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..', '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/compare.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/compare.min.js'), 'utf8');

function makeRow(cmid, delta) {
    const listeners = {};
    return {
        dataset: {cmid: cmid === undefined ? undefined : String(cmid), delta: String(delta)},
        addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
        fire(name) { (listeners[name] || []).forEach(fn => fn({preventDefault() { /* noop */ }, key: 'Enter'})); },
    };
}

function makeHeader() {
    const listeners = {};
    const attrs = {};
    return {
        addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
        fire(name) { (listeners[name] || []).forEach(fn => fn({preventDefault() { /* noop */ }, key: 'Enter'})); },
        setAttribute(name, value) { attrs[name] = value; },
        getAttribute(name) { return attrs[name]; },
    };
}

function makeCell() {
    return {
        clicked: 0,
        scrolledIntoView: 0,
        click() { this.clicked++; },
        scrollIntoView() { this.scrolledIntoView++; },
    };
}

function fixture({rows = [], header = null, matchingCell = null, cmpsorthidden = null} = {}) {
    const dispatched = [];
    const tbody = {
        appendChild() { /* order tracked separately via `rows` array mutation below */ },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-region="compare-row"]');
            return rows;
        },
    };
    const table = {
        querySelector(selector) {
            // The sort button and its column header share one fixture: the button takes the
            // click, the column header carries aria-sort (task 3510).
            if (selector.includes('compare-sort-header') || selector.includes('compare-sort-column')) {
                return header;
            }
            if (selector === 'tbody') {
                return tbody;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (selector.includes('compare-row')) {
                return rows;
            }
            return [];
        },
    };
    const root = {
        dataset: {},
        dispatchEvent(event) { dispatched.push(event); },
        querySelector(selector) {
            if (selector.includes('compare-table')) {
                return table;
            }
            if (selector.includes('cmpsort-hidden')) {
                return cmpsorthidden;
            }
            const match = selector.match(/data-cmid="([^"]*)"/);
            if (match && matchingCell && String(matchingCell.cmid) === match[1]) {
                return matchingCell.cell;
            }
            return null;
        },
    };
    const document = {
        querySelector(selector) {
            assert.equal(selector, '[data-region="datacurso-heatmap-report"]');
            return root;
        },
    };
    return {root, table, tbody, rows, dispatched, document, cmpsorthidden};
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
            assert.equal(name, 'local_datacurso_heatmap/compare');
            assert.equal(dependencies.length, 1);
            assert.equal(dependencies[0], 'exports');
            const exportsobj = {};
            exports = factory(exportsobj) || exportsobj;
        },
    }, {filename: 'compare.min.js'});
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
    const load = document => amd ? loadAmd(document) : loadSource(document);

    test(`${implementation}: no-ops when the compare table is absent from the page`, () => {
        const {document} = fixture({rows: []});
        // fixture() above always has a table stub; simulate the "no comparison rendered" case.
        document.querySelector = selector => {
            assert.equal(selector, '[data-region="datacurso-heatmap-report"]');
            return {dataset: {}, querySelector: () => null};
        };
        assert.doesNotThrow(() => load(document).init());
    });

    test(`${implementation}: does not wire twice on the same root`, () => {
        const header = makeHeader();
        const {document} = fixture({rows: [], header});
        const exportsobj = load(document);
        exportsobj.init();
        exportsobj.init();
        header.fire('click');
        // If wired twice, one `fire('click')` would invoke the toggle twice, ending back on
        // 'descending' instead of the single-wire first-click 'ascending'.
        assert.equal(header.getAttribute('aria-sort'), 'ascending');
    });

    test(`${implementation}: clicking the sort header toggles aria-sort ascending then descending`, () => {
        const header = makeHeader();
        const {document} = fixture({rows: [], header});
        load(document).init();
        header.fire('click');
        assert.equal(header.getAttribute('aria-sort'), 'ascending');
        header.fire('click');
        assert.equal(header.getAttribute('aria-sort'), 'descending');
    });

    test(`${implementation}: rows the server already sorted biggest drop first toggle to descending first`, () => {
        const header = makeHeader();
        header.setAttribute('aria-sort', 'ascending');
        const {document} = fixture({rows: [], header});
        load(document).init();
        header.fire('click');
        assert.equal(header.getAttribute('aria-sort'), 'descending');
    });

    test(`${implementation}: sorting puts the biggest reach drop first (ascending signed pp)`, () => {
        const rowa = makeRow(1, -5);
        const rowb = makeRow(2, -20);
        const header = makeHeader();
        const appended = [];
        const {document, tbody} = fixture({rows: [rowa, rowb], header});
        tbody.appendChild = row => appended.push(row);
        load(document).init();
        header.fire('click');
        // Ascending by signed pp: -20 (rowb, the bigger drop) sorts before -5 (rowa).
        assert.deepEqual(appended, [rowb, rowa]);
    });

    test(`${implementation}: clicking a row with a real cmid clicks and scrolls its map cell`, () => {
        const cell = makeCell();
        const row = makeRow(7, 10);
        const {document} = fixture({rows: [row], matchingCell: {cmid: 7, cell}});
        load(document).init();
        row.fire('click');
        assert.equal(cell.clicked, 1);
        assert.equal(cell.scrolledIntoView, 1);
    });

    test(`${implementation}: there is no course-page row any more: a cmid 0 row opens nothing`, () => {
        const row = makeRow(0, -14.3);
        const {document, dispatched} = fixture({rows: [row]});
        load(document).init();
        row.fire('click');
        assert.equal(dispatched.length, 0);
    });

    test(`${implementation}: a row whose cmid has no matching map cell does not throw`, () => {
        const row = makeRow(999, 3);
        const {document} = fixture({rows: [row]});
        load(document).init();
        assert.doesNotThrow(() => row.fire('click'));
    });

    // Report-export change: the compare tab's own "Descargar" card carries a hidden `cmpsort`
    // input (view_state's own `''|asc|desc` whitelist) so an export reflects the CURRENT on-screen
    // sort order, never just the default row order.
    test(`${implementation}: sorting ascending writes 'asc' to the hidden cmpsort input`, () => {
        const header = makeHeader();
        const cmpsorthidden = {value: ''};
        const {document} = fixture({rows: [], header, cmpsorthidden});
        load(document).init();
        header.fire('click');
        assert.equal(header.getAttribute('aria-sort'), 'ascending');
        assert.equal(cmpsorthidden.value, 'asc');
    });

    test(`${implementation}: toggling to descending writes 'desc' to the hidden cmpsort input`, () => {
        const header = makeHeader();
        const cmpsorthidden = {value: ''};
        const {document} = fixture({rows: [], header, cmpsorthidden});
        load(document).init();
        header.fire('click');
        header.fire('click');
        assert.equal(header.getAttribute('aria-sort'), 'descending');
        assert.equal(cmpsorthidden.value, 'desc');
    });

    test(`${implementation}: no cmpsort-hidden input on the page does not throw when sorting`, () => {
        const header = makeHeader();
        const {document} = fixture({rows: [], header, cmpsorthidden: null});
        load(document).init();
        assert.doesNotThrow(() => header.fire('click'));
    });
}
