/* Unit tests for the 7x24 calendar's hover/focus status line (spec P2, D8, B10). */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const plugin = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(plugin, 'amd/src/calendar.js'), 'utf8');
const runtime = fs.readFileSync(path.join(plugin, 'amd/build/calendar.min.js'), 'utf8');

function makeCell(label) {
    const listeners = {};
    return {
        label,
        getAttribute(name) { assert.equal(name, 'aria-label'); return this.label; },
        addEventListener(name, fn) { listeners[name] = [...(listeners[name] || []), fn]; },
        listeners,
    };
}

function fixture(cellLabels, hasStatus = true) {
    const status = hasStatus ? {textContent: ''} : null;
    const cells = cellLabels.map(makeCell);
    const root = {
        dataset: {},
        querySelector(selector) {
            if (selector.includes('calendar-status')) {
                return status;
            }
            return null;
        },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-region="calendar-cell"]');
            return cells;
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datcursoheatmap-report"]'); return root; }};
    return {root, status, cells, document};
}

const loadAmd = document => {
    let exports;
    vm.runInNewContext(runtime, {
        document,
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datcursoheatmap/calendar');
            assert.equal(dependencies.length, 0);
            exports = factory();
        },
    }, {filename: 'calendar.min.js'});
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

    test(`${implementation}: hovering a cell shows its aria-label in the status line`, () => {
        const {document, cells, status} = fixture(['Sunday at 0:00: 3.0 active students on average.']);
        load(document).init();
        cells[0].listeners.mouseenter.forEach(fn => fn());
        assert.equal(status.textContent, 'Sunday at 0:00: 3.0 active students on average.');
    });

    test(`${implementation}: leaving a cell clears the status line`, () => {
        const {document, cells, status} = fixture(['some label']);
        load(document).init();
        cells[0].listeners.mouseenter.forEach(fn => fn());
        cells[0].listeners.mouseleave.forEach(fn => fn());
        assert.equal(status.textContent, '');
    });

    test(`${implementation}: focusing a cell (keyboard) shows the same label as hover, blur clears it`, () => {
        const {document, cells, status} = fixture(['some label']);
        load(document).init();
        cells[0].listeners.focus.forEach(fn => fn());
        assert.equal(status.textContent, 'some label');
        cells[0].listeners.blur.forEach(fn => fn());
        assert.equal(status.textContent, '');
    });

    test(`${implementation}: no-ops when there is no status region`, () => {
        const {document} = fixture(['some label'], false);
        assert.doesNotThrow(() => load(document).init());
    });

    test(`${implementation}: no-ops when there are no calendar cells`, () => {
        const {document} = fixture([]);
        assert.doesNotThrow(() => load(document).init());
    });

    test(`${implementation}: does not wire twice on the same root`, () => {
        const {document, cells} = fixture(['some label']);
        const exportsobj = load(document);
        exportsobj.init();
        exportsobj.init();
        assert.equal(cells[0].listeners.mouseenter.length, 1);
    });

    test(`${implementation}: hover/focus only ever set textContent, never insert or remove DOM ` +
        'nodes (the actual mechanism behind the reported "hovering shifts the layout" bug)', () => {
        const {document, cells, status} = fixture(['Sunday at 0:00: 3.0 active students on average.']);
        // A minimal status double with no appendChild/insertBefore/removeChild at all: if the
        // module ever tried to insert or remove an element instead of just setting textContent,
        // this would throw (TypeError: status.appendChild is not a function) rather than silently
        // pass.
        load(document).init();
        assert.doesNotThrow(() => cells[0].listeners.mouseenter.forEach(fn => fn()));
        assert.doesNotThrow(() => cells[0].listeners.mouseleave.forEach(fn => fn()));
        assert.equal(typeof status.appendChild, 'undefined');
        assert.equal(typeof status.removeChild, 'undefined');
    });
}

/**
 * Round-3 UX redesign, item 2 (the reported bug): "hovering the cells shows info and SHIFTS the
 * layout". amd/src/calendar.js only ever sets `textContent` on the status line (see the test
 * above), so the actual fix is CSS: the status line must reserve a fixed min-height, so it never
 * changes size going from empty to holding a cell's aria-label, however long that text is.
 */
test('styles.css reserves a fixed min-height for .local-datcursoheatmap-calendar-status, ' +
    'so no hover/focus interaction can change the calendar\'s layout', () => {
    const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
    const rule = css.match(/\.local-datcursoheatmap-calendar-status\s*\{([^}]*)\}/);
    assert.ok(rule, 'styles.css must define a rule for .local-datcursoheatmap-calendar-status');
    assert.match(rule[1], /min-height\s*:/, 'the rule must set a min-height (fixed, non-zero space)');
});
