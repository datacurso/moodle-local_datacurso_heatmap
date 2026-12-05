/* Unit tests for the 7x24 calendar's hover status line. */
'use strict';
// Cases: MDL-UNIT-030.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {createLoader, coreStrStub, langPack} = require('./helpers/amd_module.cjs');

const plugin = path.resolve(__dirname, '..', '..');

/**
 * Build a minimal fake table: one <thead> row (corner + hour headers) and one <tbody> row (a day
 * header th + a handful of td cells), just enough surface for calendar.js's own DOM calls
 * (querySelector, closest, cellIndex, parentElement, contains, dataset) without a real DOM lib.
 *
 * @param {{bucket: ?number, text: string}[]} cellspecs One entry per data cell in the row, in
 *        column order; a cell with `bucket: null` is a no-data cell.
 * @returns {{table: object, cells: object[]}}
 */
function makeTable(cellspecs) {
    const headertexts = ['Day \\ Hour', ...cellspecs.map((unused, index) => String(index).padStart(2, '0'))];
    const headercells = headertexts.map(text => ({textContent: text}));
    const headerrow = {children: headercells};

    const dayheader = {textContent: 'Monday'};
    const row = {
        querySelector(selector) {
            assert.equal(selector, 'th[scope="row"]');
            return dayheader;
        },
    };

    const cells = cellspecs.map((spec, index) => {
        const hasbucket = spec.bucket !== null;
        const nodataspan = {}; // Stands in for the nodata cell's sr-only <span> child node.
        const cell = {
            textContent: spec.text,
            cellIndex: index + 1, // Index 0 in the row is the day <th>, not a data cell.
            parentElement: row,
            hasAttribute(name) {
                if (name === 'data-outofperiod') {
                    return Boolean(spec.outofperiod);
                }
                assert.equal(name, 'data-bucket');
                return hasbucket;
            },
            closest(selector) {
                assert.equal(selector, 'td');
                return cell;
            },
            contains(node) {
                return node === cell || node === nodataspan;
            },
            nodataspan,
        };
        return cell;
    });

    const listeners = {};
    const table = {
        dataset: {},
        querySelector(selector) {
            assert.equal(selector, 'thead tr');
            return headerrow;
        },
        addEventListener(name, fn) {
            listeners[name] = [...(listeners[name] || []), fn];
        },
        contains(node) {
            return cells.includes(node);
        },
        listeners,
    };
    return {table, cells};
}

function fixture(cellspecs, hasStatus = true, hasTable = true) {
    const status = hasStatus ? {textContent: ''} : null;
    const {table, cells} = makeTable(cellspecs);
    const root = {
        dataset: {},
        querySelector(selector) {
            if (selector.includes('calendar-status')) {
                return status;
            }
            if (selector.includes('calendar-table')) {
                return hasTable ? table : null;
            }
            return null;
        },
    };
    const document = {querySelector(selector) { assert.equal(selector, '[data-region="datacurso-heatmap-report"]'); return root; }};
    return {root, status, table, cells, document};
}

const fire = (target, name, event = {}) => target.listeners[name].forEach(fn => fn(event));

/**
 * Load the calendar module with a core/str double answering from one of the plugin's languages.
 *
 * @param {Object} document Fake document.
 * @param {boolean} build True for the Grunt build, false for the ES source.
 * @param {string} lang Language of the core/str double.
 * @return {{module: Object, str: Object}} The module's exports and the core/str double.
 */
const loadModule = (document, build, lang = 'en') => {
    const str = coreStrStub(langPack(lang));
    const load = createLoader({document}, {'core/str': str}, build);
    return {module: load('local_datacurso_heatmap/calendar'), str};
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const load = (document, lang) => loadModule(document, amd, lang).module;

    test(`${implementation}: hovering a data cell builds its status text from the row/column ` +
        'headers and the cell\'s own text', async() => {
        const {document, table, cells, status} = fixture([{bucket: 2, text: '3'}]);
        await load(document).init();
        fire(table, 'mouseover', {target: cells[0]});
        assert.equal(status.textContent, 'Monday 00:00, 3 active students');
    });

    test(`${implementation}: hovering a no-data cell uses the no-data format instead`, async() => {
        const {document, table, cells, status} = fixture([{bucket: null, text: '—'}]);
        await load(document).init();
        fire(table, 'mouseover', {target: cells[0]});
        assert.equal(status.textContent, 'Monday 00:00, no data');
    });

    test(`${implementation}: hovering an out-of-period cell says it is outside the available period`, async() => {
        const {document, table, cells, status} = fixture([{bucket: null, text: '', outofperiod: true}]);
        await load(document).init();
        fire(table, 'mouseover', {target: cells[0]});
        assert.equal(status.textContent, 'Monday 00:00, outside the available period');
    });

    test(`${implementation}: moving the mouse to a different cell's column is reflected in the text`, async() => {
        const {document, table, cells, status} = fixture([{bucket: 2, text: '3'}, {bucket: 4, text: '9'}]);
        await load(document).init();
        fire(table, 'mouseover', {target: cells[0]});
        assert.equal(status.textContent, 'Monday 00:00, 3 active students');
        fire(table, 'mouseover', {target: cells[1]});
        assert.equal(status.textContent, 'Monday 01:00, 9 active students');
    });

    test(`${implementation}: moving the mouse off the table clears the status line`, async() => {
        const {document, table, cells, status} = fixture([{bucket: 2, text: '3'}]);
        await load(document).init();
        fire(table, 'mouseover', {target: cells[0]});
        fire(table, 'mouseout', {target: cells[0], relatedTarget: null});
        assert.equal(status.textContent, '');
    });

    test(`${implementation}: moving the mouse to a child node still inside the same cell does not ` +
        'clear the status line (e.g. the no-data cell\'s own sr-only span)', async() => {
        const {document, table, cells, status} = fixture([{bucket: null, text: '—'}]);
        await load(document).init();
        fire(table, 'mouseover', {target: cells[0]});
        fire(table, 'mouseout', {target: cells[0], relatedTarget: cells[0].nodataspan});
        assert.equal(status.textContent, 'Monday 00:00, no data');
    });

    test(`${implementation}: no-ops when there is no status region`, async() => {
        const {document} = fixture([{bucket: 2, text: '3'}], false);
        await assert.doesNotReject(async() => load(document).init());
    });

    test(`${implementation}: no-ops when there is no calendar table`, async() => {
        const {document} = fixture([{bucket: 2, text: '3'}], true, false);
        await assert.doesNotReject(async() => load(document).init());
    });

    test(`${implementation}: does not wire a second pair of listeners on the same root`, async() => {
        const {document, table, cells, status} = fixture([{bucket: 2, text: '3'}]);
        const exportsobj = load(document);
        await exportsobj.init();
        await exportsobj.init();
        assert.equal(table.listeners.mouseover.length, 1);
        fire(table, 'mouseover', {target: cells[0]});
        assert.equal(status.textContent, 'Monday 00:00, 3 active students');
    });

    test(`${implementation}: hover only ever sets textContent, never inserts or removes DOM nodes ` +
        '(the actual mechanism behind the reported "hovering shifts the layout" bug)', async() => {
        const {document, table, cells, status} = fixture([{bucket: 2, text: '3'}]);
        // A minimal status double with no appendChild/insertBefore/removeChild at all: if the
        // module ever tried to insert or remove an element instead of just setting textContent,
        // this would throw (TypeError: status.appendChild is not a function) rather than silently
        // pass.
        await load(document).init();
        assert.doesNotThrow(() => fire(table, 'mouseover', {target: cells[0]}));
        assert.doesNotThrow(() => fire(table, 'mouseout', {target: cells[0], relatedTarget: null}));
        assert.equal(typeof status.appendChild, 'undefined');
        assert.equal(typeof status.removeChild, 'undefined');
    });

    test(`${implementation}: never wires a focus/blur handler (keyboard users rely on native ` +
        'table navigation instead)', async() => {
        const {document, table, cells} = fixture([{bucket: 2, text: '3'}]);
        await load(document).init();
        fire(table, 'mouseover', {target: cells[0]}); // Ensure the module ran at all.
        assert.equal(table.listeners.focus, undefined);
        assert.equal(table.listeners.blur, undefined);
    });

    test(`${implementation}: the status texts come from core/str in the page language, not from the table`, async() => {
        const {document, table, cells, status} = fixture([{bucket: 2, text: '3'}, {bucket: null, text: '—'},
            {bucket: null, text: '', outofperiod: true}]);
        const {module, str} = loadModule(document, amd, 'es');
        await module.init();
        fire(table, 'mouseover', {target: cells[0]});
        assert.equal(status.textContent, 'Monday 00:00, 3 estudiantes activos');
        fire(table, 'mouseover', {target: cells[1]});
        assert.equal(status.textContent, 'Monday 01:00, sin datos');
        fire(table, 'mouseover', {target: cells[2]});
        assert.equal(status.textContent, 'Monday 02:00, fuera del período disponible');
        assert.deepEqual(str.requests.map(request => request.key),
            ['calendar:statusformat', 'calendar:statusnodata', 'calendar:statusoutofperiod']);
    });
}

/**
 * "hovering the cells shows info and SHIFTS the
 * layout". amd/src/calendar.js only ever sets `textContent` on the status line (see the test
 * above), so the actual fix is CSS: the status line must reserve a fixed min-height, so it never
 * changes size going from empty to holding a cell's status text, however long that text is.
 */
test('styles.css reserves a fixed min-height for .local-datacurso-heatmap-calendar-status, ' +
    'so no hover interaction can change the calendar\'s layout', () => {
    const css = fs.readFileSync(path.join(plugin, 'styles.css'), 'utf8');
    const rule = css.match(/\.local-datacurso-heatmap-calendar-status\s*\{([^}]*)\}/);
    assert.ok(rule, 'styles.css must define a rule for .local-datacurso-heatmap-calendar-status');
    assert.match(rule[1], /min-height\s*:/, 'the rule must set a min-height (fixed, non-zero space)');
});

test('calendar.mustache no longer carries the hover status texts for the JavaScript', () => {
    const template = fs.readFileSync(path.join(plugin, 'templates/calendar.mustache'), 'utf8');
    assert.doesNotMatch(template, /data-(status-format|nodata-text|outofperiod-text)=/);
});
