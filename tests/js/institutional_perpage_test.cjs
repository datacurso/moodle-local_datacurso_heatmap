/*
 * Task 3215: each table of the institutional view has a "Rows per page" select (10, 20, 50, 100).
 * Choosing a value calls core's dynamic table setPageSize() on the table of the same section, so
 * the size travels with every later AJAX refresh (paging, sorting, filtering). After a refresh the
 * select shows the table's real size, and none of its options when core's "Show all" is used.
 *
 * Run: node --test tests/js/institutional_perpage_test.cjs
 */
'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createLoader} = require('./helpers/amd_module.cjs');

const NAME = 'local_datacurso_heatmap/institutional_perpage';
const SELECT = 'select[data-action="local_datacurso_heatmap-perpage"]';
const TABLE = '[data-region="core_table/dynamic"]';
const EVENTS = {tableContentRefreshed: 'core_table/dynamic:tableContentRefreshed'};
// The ES source reads the default export, the AMD build the module object itself.
const events = Object.assign({default: EVENTS}, EVENTS);

/**
 * One section with its table and its select.
 *
 * @param {string} region Section region.
 * @param {number} size Page size of the table.
 * @returns {Object}
 */
const section = (region, size) => {
    const node = {region};
    node.table = {region, dataset: {tablePageSize: String(size)}};
    node.querySelector = selector => (selector === TABLE ? node.table : null);
    const options = [10, 20, 50, 100].map(value => ({value: String(value)}));
    node.select = {
        options,
        selectedIndex: options.findIndex(option => option.value === String(size)),
        get value() {
            return this.selectedIndex < 0 ? '' : options[this.selectedIndex].value;
        },
        set value(value) {
            this.selectedIndex = options.findIndex(option => option.value === value);
        },
        closest: selector => {
            if (selector === SELECT) {
                return node.select;
            }
            return selector === 'section' ? node : null;
        },
    };
    return node;
};

/**
 * A minimal document holding the two sections and recording its listeners.
 *
 * @returns {Object}
 */
const fixture = () => {
    const listeners = {};
    const sections = [section('subcategories', 20), section('courses', 50)];
    const document = {
        querySelectorAll: selector => (selector === SELECT ? sections.map(item => item.select) : []),
        addEventListener: (type, listener) => {
            listeners[type] = listener;
        },
    };
    return {document, listeners, sections};
};

for (const [implementation, amd] of [['source', false], ['distribution', true]]) {
    const load = fx => {
        const calls = [];
        const dynamic = {
            setPageSize: (table, size) => {
                calls.push({table, size});
                table.dataset.tablePageSize = String(size);
                return Promise.resolve(table);
            },
            getPageSize: table => table.dataset.tablePageSize,
        };
        const exception = () => undefined;
        const module = createLoader({document: fx.document}, {
            'core_table/dynamic': dynamic,
            'core_table/local/dynamic/events': events,
            'core/notification': Object.assign({default: {exception}}, {exception}),
        }, amd)(NAME);
        return {module, calls};
    };

    test(`${implementation}: choosing a size resizes the table of the same section`, () => {
        const fx = fixture();
        const {module, calls} = load(fx);
        module.init();
        const courses = fx.sections[1];
        courses.select.value = '10';
        fx.listeners.change({target: courses.select});
        assert.equal(calls.length, 1);
        assert.equal(calls[0].table, courses.table);
        assert.equal(calls[0].size, 10);
    });

    test(`${implementation}: other selects of the page are ignored`, () => {
        const fx = fixture();
        const {module, calls} = load(fx);
        module.init();
        fx.listeners.change({target: {closest: () => null}});
        fx.listeners.change({target: {}});
        assert.equal(calls.length, 0);
    });

    test(`${implementation}: after a refresh the select shows the real size, none for "Show all"`, () => {
        const fx = fixture();
        const {module} = load(fx);
        module.init();
        const listener = fx.listeners['core_table/dynamic:tableContentRefreshed'];
        assert.equal(typeof listener, 'function');
        const [subcategories, courses] = fx.sections;
        // The refreshed table replaces the old node: the module looks it up again.
        courses.table = {dataset: {tablePageSize: '5000'}};
        subcategories.table = {dataset: {tablePageSize: '100'}};
        listener({target: courses.table});
        assert.equal(courses.select.selectedIndex, -1);
        assert.equal(subcategories.select.value, '100');
    });
}
