/* Unit tests for the before/after table's interactivity: a click on a row of the Report Builder table
   opens the activity detail drawer. The table is replaced by Report Builder on every page, sort and
   filter, so the click is handled by delegation on the report root. */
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

/**
 * A table row with the activity button of its first cell.
 *
 * @param {?string} cmid Course module id of the button, null for a row without one.
 * @returns {Object}
 */
function makeRow(cmid) {
    const button = cmid === null ? null : {dataset: {cmid: String(cmid)}};
    return {
        querySelector(selector) {
            assert.equal(selector, '[data-action="compare-open-activity"]');
            return button;
        },
    };
}

/**
 * A click target inside a row of the table (or outside it).
 *
 * @param {?Object} row Row the target sits in.
 * @param {boolean} insidetable Whether the table wrapper holds the target.
 * @returns {Object}
 */
function makeTarget(row, insidetable = true) {
    return {
        closest(selector) {
            if (selector === '[data-region="compare-table-wrap"], [data-region="activities-table-wrap"]') {
                return insidetable ? {} : null;
            }
            if (selector === 'tr') {
                return row;
            }
            return null;
        },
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

function fixture({matchingCell = null, extras = {}} = {}) {
    const listeners = [];
    const root = {
        dataset: {},
        addEventListener(name, fn) { listeners.push([name, fn]); },
        querySelector(selector) {
            if (extras[selector]) {
                return extras[selector];
            }
            const match = selector.match(/data-cmid="([^"]*)"/);
            if (match && matchingCell && String(matchingCell.cmid) === match[1]) {
                return matchingCell.cell;
            }
            return null;
        },
        click(target) { listeners.filter(([name]) => name === 'click').forEach(([, fn]) => fn({target})); },
    };
    const document = {
        querySelector(selector) {
            assert.equal(selector, '[data-region="datacurso-heatmap-report"]');
            return root;
        },
    };
    return {root, listeners, document};
}

const loadAmd = document => {
    let exports;
    vm.runInNewContext(runtime, {
        document,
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
    const context = {document, console};
    vm.createContext(context);
    vm.runInContext(source.replace('export const init', 'const init') + '\nthis.module = {init};', context);
    return context.module;
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const load = document => amd ? loadAmd(document) : loadSource(document);

    test(`${implementation}: no-ops when the report root is absent from the page`, () => {
        const document = {querySelector: () => null};
        assert.doesNotThrow(() => load(document).init());
    });

    test(`${implementation}: does not wire twice on the same root`, () => {
        const {document, listeners} = fixture();
        const exportsobj = load(document);
        exportsobj.init();
        exportsobj.init();
        assert.equal(listeners.length, 1);
    });

    test(`${implementation}: clicking a row with a real cmid clicks and scrolls its map cell`, () => {
        const cell = makeCell();
        const {root, document} = fixture({matchingCell: {cmid: 7, cell}});
        load(document).init();
        root.click(makeTarget(makeRow(7)));
        assert.equal(cell.clicked, 1);
        assert.equal(cell.scrolledIntoView, 1);
    });

    test(`${implementation}: a click outside the table opens nothing`, () => {
        const cell = makeCell();
        const {root, document} = fixture({matchingCell: {cmid: 7, cell}});
        load(document).init();
        root.click(makeTarget(makeRow(7), false));
        assert.equal(cell.clicked, 0);
    });

    test(`${implementation}: a row without an activity button opens nothing`, () => {
        const cell = makeCell();
        const {root, document} = fixture({matchingCell: {cmid: 7, cell}});
        load(document).init();
        assert.doesNotThrow(() => root.click(makeTarget(makeRow(null))));
        assert.doesNotThrow(() => root.click(makeTarget(null)));
        assert.equal(cell.clicked, 0);
    });

    test(`${implementation}: a cmid 0 or empty opens nothing`, () => {
        const cell = makeCell();
        const {root, document} = fixture({matchingCell: {cmid: 0, cell}});
        load(document).init();
        root.click(makeTarget(makeRow(0)));
        root.click(makeTarget(makeRow('')));
        assert.equal(cell.clicked, 0);
    });

    test(`${implementation}: a row whose cmid has no matching map cell does not throw`, () => {
        const {root, document} = fixture();
        load(document).init();
        assert.doesNotThrow(() => root.click(makeTarget(makeRow(999))));
    });

    test(`${implementation}: the click survives a table that Report Builder replaces`, () => {
        // The listener sits on the root, not on the rows: rows created later still answer.
        const cell = makeCell();
        const {root, document} = fixture({matchingCell: {cmid: 11, cell}});
        load(document).init();
        const replacementrow = makeRow(11);
        root.click(makeTarget(replacementrow));
        assert.equal(cell.clicked, 1);
    });

    // The map tab's "View as table" switch: the map and the activities table share one place.
    const switchFixture = () => {
        const buttons = ['map', 'table'].map(view => {
            const attrs = {'aria-pressed': view === 'map' ? 'true' : 'false'};
            const classes = new Set(view === 'map' ? ['active'] : []);
            return {
                dataset: {view},
                attrs,
                classList: {
                    toggle(name, force) { if (force) { classes.add(name); } else { classes.delete(name); } },
                    contains: name => classes.has(name),
                },
                setAttribute(name, value) { attrs[name] = value; },
            };
        });
        const visual = {hidden: false};
        const wrap = {hidden: true};
        const group = {querySelectorAll: () => buttons};
        const extras = {
            '[data-region="map-visual"]': visual,
            '[data-region="activities-table-wrap"]': wrap,
            '[data-region="map-view-toggle"]': group,
        };
        return {buttons, visual, wrap, extras};
    };
    const clickButton = (root, button) => root.click({
        closest(selector) {
            return selector === '[data-region="map-view-toggle"] [data-view]' ? button : null;
        },
    });

    test(`${implementation}: a click in the activities table opens the activity like the before/after table`, () => {
        const cell = makeCell();
        const {root, document} = fixture({matchingCell: {cmid: 5, cell}});
        load(document).init();
        root.click(makeTarget(makeRow(5)));
        assert.equal(cell.clicked, 1);
    });

    test(`${implementation}: "View as table" hides the map and shows the table, and the map button brings it back`, () => {
        const {buttons, visual, wrap, extras} = switchFixture();
        const {root, document} = fixture({extras});
        load(document).init();
        clickButton(root, buttons[1]);
        assert.equal(visual.hidden, true);
        assert.equal(wrap.hidden, false);
        assert.equal(buttons[1].attrs['aria-pressed'], 'true');
        assert.equal(buttons[0].attrs['aria-pressed'], 'false');
        assert.equal(buttons[1].classList.contains('active'), true);
        assert.equal(buttons[0].classList.contains('active'), false);
        clickButton(root, buttons[0]);
        assert.equal(visual.hidden, false);
        assert.equal(wrap.hidden, true);
        assert.equal(buttons[0].attrs['aria-pressed'], 'true');
    });

    test(`${implementation}: the switch does nothing when the map has no table`, () => {
        const {root, document} = fixture();
        load(document).init();
        assert.doesNotThrow(() => clickButton(root, {dataset: {view: 'table'}, setAttribute() { /* noop */ }}));
    });
}
